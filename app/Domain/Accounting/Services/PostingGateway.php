<?php

namespace App\Domain\Accounting\Services;

use App\Domain\Accounting\Enums\VoucherType;
use App\Domain\Accounting\Exceptions\PostingRejected;
use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Models\PostingRequest;
use App\Domain\Audit\AuditLogger;
use App\Domain\Shared\Money\Money;
use App\Domain\Staff\SeparationOfDuties;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The single door from operational modules into the ledger.
 *
 * With verification on (default), submit() validates the proposed entry and stores it as a pending
 * PostingRequest; approve() — by someone other than the creator, holding accounting.verify — posts
 * exactly what was stored through PostingService and stamps the source record. reject() needs a
 * reason and posts nothing. cancel() withdraws a pending request (e.g. its document was voided).
 * With verification off, submit() posts immediately.
 */
class PostingGateway
{
    public function __construct(
        private PostingService $posting,
        private AccountingSettings $settings,
        private SeparationOfDuties $sod,
        private AuditLogger $audit,
    ) {}

    public function submit(
        string $category, VoucherType $type, CarbonInterface|string $date, string $narration, array $lines,
        ?Model $source = null, ?string $idempotencyKey = null,
    ): JournalEntry|PostingRequest {
        if (! $this->settings->requiresVerification()) {
            return $this->posting->post($type, $date, $narration, $lines, $source, $idempotencyKey);
        }
        if ($idempotencyKey && ($entry = JournalEntry::where('idempotency_key', $idempotencyKey)->first())) {
            return $entry;
        }
        if ($idempotencyKey && ($existing = PostingRequest::where('idempotency_key', $idempotencyKey)->first())) {
            return $existing;
        }

        $total = $this->posting->validate($date, $narration, $lines);
        $request = new PostingRequest;
        $request->forceFill([
            'category' => $category, 'voucher_type' => $type, 'entry_date' => Carbon::parse($date)->toDateString(),
            'narration' => mb_substr(trim($narration), 0, 500), 'lines' => $this->serialise($lines), 'amount_base' => $total,
            'source_type' => $source?->getMorphClass(), 'source_id' => $source?->getKey(),
            'idempotency_key' => $idempotencyKey, 'status' => 'pending', 'created_by' => $this->creatorOf($source),
        ])->save();
        $this->audit->log('verification.submitted', $request, null, ['category' => $category, 'amount' => $total, 'narration' => $request->narration]);
        \App\Domain\Notifications\FinancialAlerts::afterCommit(fn ($alerts) => $alerts->pendingVerification($request));

        return $request;
    }

    /** A review-only item (nothing to post), e.g. a credit limit override. */
    public function submitReview(string $category, string $narration, ?Model $source = null, string $amountBase = '0', ?string $key = null): ?PostingRequest
    {
        if (! $this->settings->requiresVerification()) {
            return null;
        }
        $request = new PostingRequest;
        $request->forceFill([
            'category' => $category, 'voucher_type' => null, 'narration' => mb_substr($narration, 0, 500), 'amount_base' => Money::round($amountBase, 3),
            'source_type' => $source?->getMorphClass(), 'source_id' => $source?->getKey(), 'idempotency_key' => $key,
            'status' => 'pending', 'created_by' => auth()->id(),
        ])->save();
        $this->audit->log('verification.submitted', $request, null, ['category' => $category, 'narration' => $request->narration]);
        \App\Domain\Notifications\FinancialAlerts::afterCommit(fn ($alerts) => $alerts->pendingVerification($request));

        return $request;
    }

    public function approve(PostingRequest $request): PostingRequest
    {
        $this->authorize();

        return DB::transaction(function () use ($request) {
            $request = PostingRequest::lockForUpdate()->findOrFail($request->id);
            if (! $request->isPending()) {
                throw new PostingRejected('This entry has already been '.$request->status.'.');
            }
            $this->sod->assertNotCreator(auth()->user(), $request);

            $entry = null;
            if (! $request->isReviewOnly()) {
                $source = $request->source_type ? $request->source()->first() : null;
                $entry = $this->posting->post($request->voucher_type, $request->entry_date, $request->narration,
                    $this->deserialise($request->lines), $source, $request->idempotency_key);
                $this->stamp($source, $entry);
            }
            $request->forceFill(['status' => 'approved', 'verified_by' => auth()->id(), 'verified_at' => now(), 'journal_entry_id' => $entry?->id])->save();
            $this->audit->log('verification.approved', $request, null, ['journal_entry' => $entry?->number]);

            return $request;
        });
    }

    public function reject(PostingRequest $request, string $reason): PostingRequest
    {
        $this->authorize();
        if (trim($reason) === '') {
            throw new PostingRejected('A reason is required to reject.');
        }

        return DB::transaction(function () use ($request, $reason) {
            $request = PostingRequest::lockForUpdate()->findOrFail($request->id);
            if (! $request->isPending()) {
                throw new PostingRejected('This entry has already been '.$request->status.'.');
            }
            $this->sod->assertNotCreator(auth()->user(), $request);
            $request->forceFill(['status' => 'rejected', 'verified_by' => auth()->id(), 'verified_at' => now(), 'rejection_reason' => mb_substr(trim($reason), 0, 255)])->save();
            $this->audit->log('verification.rejected', $request, null, ['reason' => $request->rejection_reason]);

            return $request;
        });
    }

    /** Withdraw a pending request by key (its document was voided before verification). */
    public function cancel(string $idempotencyKey, string $reason): void
    {
        $request = PostingRequest::where('idempotency_key', $idempotencyKey)->where('status', 'pending')->lockForUpdate()->first();
        if ($request) {
            $request->forceFill(['status' => 'cancelled', 'cancel_reason' => mb_substr($reason, 0, 255)])->save();
            $this->audit->log('verification.cancelled', $request, null, ['reason' => $reason]);
        }
    }

    public function latestFor(Model $source): ?PostingRequest
    {
        return PostingRequest::where('source_type', $source->getMorphClass())->where('source_id', $source->getKey())->latest('id')->first();
    }

    // ------------------------------------------------------------------------------------

    private function serialise(array $lines): array
    {
        return array_map(fn ($l) => [
            'account_id' => $l['account'] instanceof Account ? $l['account']->id : (int) $l['account'],
            'debit' => isset($l['debit']) ? Money::round($l['debit'], 3) : null,
            'credit' => isset($l['credit']) ? Money::round($l['credit'], 3) : null,
            'description' => $l['description'] ?? null,
            'party_type' => ($l['party'] ?? null)?->getMorphClass(),
            'party_id' => ($l['party'] ?? null)?->getKey(),
        ], array_values($lines));
    }

    private function deserialise(array $lines): array
    {
        return array_map(function ($l) {
            $party = null;
            if ($l['party_type']) {
                $class = Relation::getMorphedModel($l['party_type']) ?? $l['party_type'];
                $party = $class::query()->withoutGlobalScope(\Illuminate\Database\Eloquent\SoftDeletingScope::class)->find($l['party_id']);
            }

            return array_filter([
                'account' => (int) $l['account_id'], 'debit' => $l['debit'], 'credit' => $l['credit'],
                'description' => $l['description'], 'party' => $party,
            ], fn ($v) => $v !== null);
        }, $lines);
    }

    /** Link the source record to its journal entry (journal_entry_id / financially_posted_at where present). */
    private function stamp(?Model $source, JournalEntry $entry): void
    {
        if (! $source) {
            return;
        }
        $columns = Schema::getColumnListing($source->getTable());
        $changes = [];
        if (in_array('journal_entry_id', $columns, true) && ! $source->getAttribute('journal_entry_id')) {
            $changes['journal_entry_id'] = $entry->id;
        }
        if (in_array('financially_posted_at', $columns, true) && ! $source->getAttribute('financially_posted_at')) {
            $changes['financially_posted_at'] = now();
        }
        if ($changes) {
            $source->forceFill($changes)->save();
        }
    }

    /** The person accountable for the entry: who created/issued the source record, else the submitter. */
    private function creatorOf(?Model $source): ?int
    {
        // Read raw attributes: not every source has every column (ticket events have user_id, not
        // created_by), and strict mode throws on missing attributes.
        $attributes = $source?->getAttributes() ?? [];
        foreach (['created_by', 'issued_by', 'user_id', 'posted_by'] as $col) {
            if (! empty($attributes[$col])) {
                return (int) $attributes[$col];
            }
        }

        return auth()->id();
    }

    private function authorize(): void
    {
        if (! auth()->user()?->can('accounting.verify')) {
            throw new AuthorizationException('You are not allowed to verify financial entries.');
        }
    }
}
