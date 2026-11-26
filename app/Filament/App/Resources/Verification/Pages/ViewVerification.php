<?php

namespace App\Filament\App\Resources\Verification\Pages;

use App\Domain\Accounting\Models\PostingRequest;
use App\Domain\Accounting\Services\PostingGateway;
use App\Domain\Staff\SeparationOfDuties;
use App\Filament\App\Resources\Verification\VerificationResource;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;

/** @property PostingRequest $record */
class ViewVerification extends ViewRecord
{
    protected static string $resource = VerificationResource::class;

    public function getTitle(): string
    {
        return $this->record->categoryLabel().' · '.ucfirst($this->record->status);
    }

    private function canAct(): bool
    {
        return $this->record->isPending() && auth()->user()->can('accounting.verify')
            && ! app(SeparationOfDuties::class)->isCreator(auth()->user(), $this->record);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('approve')->label(fn () => $this->record->isReviewOnly() ? 'Mark reviewed' : 'Approve & post')
                ->icon('heroicon-o-check-badge')->color('success')->visible(fn () => $this->canAct())
                ->requiresConfirmation()
                ->modalDescription(fn () => $this->record->isReviewOnly()
                    ? 'Records that you reviewed this item.'
                    : 'Posts this entry to the ledger exactly as shown. Posted entries are never edited; corrections need a reversal or adjustment.')
                ->action(function () {
                    VerificationResource::attempt(fn () => app(PostingGateway::class)->approve($this->record), 'Not approved');
                    Notification::make()->success()->title(__('Approved'))->send();
                    $this->record = $this->record->fresh();
                }),

            Action::make('reject')->icon('heroicon-o-x-circle')->color('danger')->visible(fn () => $this->canAct())
                ->modalDescription(__('Nothing is posted. The creator sees your reason and corrects it (for issued documents: void and re-issue).'))
                ->schema([Textarea::make('reason')->required()->maxLength(255)])
                ->action(function (array $data) {
                    VerificationResource::attempt(fn () => app(PostingGateway::class)->reject($this->record, $data['reason']), 'Not rejected');
                    Notification::make()->success()->title(__('Rejected'))->send();
                    $this->record = $this->record->fresh();
                }),
        ];
    }
}
