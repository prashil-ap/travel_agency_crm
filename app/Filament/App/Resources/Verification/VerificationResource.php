<?php

namespace App\Filament\App\Resources\Verification;

use App\Domain\Accounting\Exceptions\PostingRejected;
use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\PostingRequest;
use App\Domain\Modules\Concerns\RequiresModule;
use App\Domain\Modules\Module;
use App\Domain\Staff\Exceptions\SelfApprovalNotAllowed;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\ViewEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Exceptions\Halt;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class VerificationResource extends Resource
{
    use \App\Filament\Shared\TranslatesResourceLabels;

    use RequiresModule;

    protected static ?string $model = PostingRequest::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShieldCheck;

    protected static string|UnitEnum|null $navigationGroup = 'Accounting';

    protected static ?int $navigationSort = 1;

    protected static ?string $navigationLabel = 'Verification';

    protected static ?string $modelLabel = 'entry for verification';

    protected static ?string $pluralModelLabel = 'Verification';

    protected static ?string $slug = 'accounting/verification';

    public static function requiredModule(): Module
    {
        return Module::Accounting;
    }

    public static function getNavigationBadge(): ?string
    {
        if (! auth()->user()?->can('accounting.verify')) {
            return null;
        }
        $n = PostingRequest::where('status', 'pending')->where('created_by', '!=', auth()->id())->count();

        return $n ? (string) $n : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function attempt(callable $callback, string $failTitle): mixed
    {
        try {
            return $callback();
        } catch (PostingRejected|SelfApprovalNotAllowed|AuthorizationException $e) {
            Notification::make()->danger()->title($failTitle)->body(__($e->getMessage()))->send();

            throw new Halt;
        }
    }

    /** Proposed lines with account names, for display. */
    public static function displayLines(PostingRequest $request): array
    {
        $accounts = Account::whereIn('id', collect($request->lines ?? [])->pluck('account_id'))->get()->keyBy('id');

        return collect($request->lines ?? [])->map(fn ($l) => [
            'account' => ($a = $accounts[$l['account_id']] ?? null) ? "{$a->code} · {$a->name}" : '#'.$l['account_id'],
            'description' => $l['description'], 'debit' => $l['debit'], 'credit' => $l['credit'],
            'party' => $l['party_type'] ? class_basename(\Illuminate\Database\Eloquent\Relations\Relation::getMorphedModel($l['party_type']) ?? $l['party_type']).' #'.$l['party_id'] : null,
        ])->all();
    }

    public static function statusColor(string $status): string
    {
        return match ($status) {
            'pending' => 'warning', 'approved' => 'success', 'rejected' => 'danger', default => 'gray',
        };
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->columns(3)->components([
            Section::make()->columnSpan(2)->columns(3)->schema([
                TextEntry::make('category')->formatStateUsing(fn ($state, PostingRequest $record) => $record->categoryLabel())->weight('bold'),
                TextEntry::make('status')->badge()->formatStateUsing(fn ($state) => ucfirst($state))->color(fn ($state) => static::statusColor($state)),
                TextEntry::make('entry_date')->date()->placeholder('-'),
                TextEntry::make('narration')->columnSpanFull(),
                TextEntry::make('creator.name')->label('Created by')->placeholder(__('System')),
                TextEntry::make('created_at')->label('Submitted')->dateTime(),
                TextEntry::make('verifier.name')->label('Verified by')->placeholder('-'),
                TextEntry::make('verified_at')->dateTime()->placeholder('-'),
                TextEntry::make('journalEntry.number')->label('Journal entry')->placeholder(__('Not posted')),
                TextEntry::make('source_link')->label('Source document')->placeholder('-')
                    ->state(fn (PostingRequest $record) => $record->source_type ? class_basename(\Illuminate\Database\Eloquent\Relations\Relation::getMorphedModel($record->source_type) ?? $record->source_type).' #'.$record->source_id : null),
                TextEntry::make('rejection_reason')->color('danger')->columnSpanFull()->visible(fn (PostingRequest $record) => $record->status === 'rejected'),
                TextEntry::make('cancel_reason')->columnSpanFull()->visible(fn (PostingRequest $record) => $record->status === 'cancelled'),
            ]),
            Section::make('Amount')->columnSpan(1)->schema([
                TextEntry::make('amount_base')->label('Total (base currency)')->weight('bold'),
                TextEntry::make('review_note')->hiddenLabel()->color('gray')->visible(fn (PostingRequest $record) => $record->isReviewOnly())
                    ->state('Review only: approving records that you checked it; nothing is posted.'),
            ]),
            Section::make('Proposed entry')->columnSpanFull()->visible(fn (PostingRequest $record) => ! $record->isReviewOnly())->schema([
                ViewEntry::make('lines')->hiddenLabel()->view('filament.app.verification.lines'),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['creator', 'verifier']))
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('created_at')->label('Submitted')->dateTime('d M Y H:i')->sortable(),
                TextColumn::make('category')->formatStateUsing(fn ($state, PostingRequest $record) => $record->categoryLabel())->badge()->color('gray'),
                TextColumn::make('narration')->limit(55)->searchable()->wrap(),
                TextColumn::make('amount_base')->label('Amount')->alignEnd(),
                TextColumn::make('creator.name')->label('Created by')->placeholder(__('System')),
                TextColumn::make('verifier.name')->label('Verified by')->placeholder('-')->toggleable(),
                TextColumn::make('status')->badge()->formatStateUsing(fn ($state) => ucfirst($state))->color(fn ($state) => static::statusColor($state)),
            ])
            ->filters([SelectFilter::make('category')->options(PostingRequest::CATEGORIES)])
            ->recordActions([ViewAction::make()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListVerifications::route('/'),
            'view' => Pages\ViewVerification::route('/{record}'),
        ];
    }
}
