<?php

namespace App\Filament\App\Resources\Expenses\Pages;

use App\Domain\Expenses\Enums\ExpenseStatus;
use App\Domain\Expenses\Models\Expense;
use App\Domain\Expenses\Services\ExpenseService;
use App\Domain\Staff\SeparationOfDuties;
use App\Filament\App\Resources\Expenses\ExpenseResource;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;

/** @property Expense $record */
class ViewExpense extends ViewRecord
{
    protected static string $resource = ExpenseResource::class;

    protected function resolveRecord(int|string $key): \Illuminate\Database\Eloquent\Model
    {
        return parent::resolveRecord($key)->load(['category.parent', 'supplier', 'paidFrom', 'creator', 'verifier', 'journalEntry', 'payments.account', 'payments.journalEntry']);
    }

    private function service(): ExpenseService
    {
        return app(ExpenseService::class);
    }

    private function done(string $title): void
    {
        Notification::make()->success()->title($title)->send();
        $this->record = $this->resolveRecord($this->record->getKey());
    }

    private function canVerify(): bool
    {
        return auth()->user()->can('expenses.approve')
            && ! app(SeparationOfDuties::class)->isCreator(auth()->user(), $this->record);
    }

    protected function getHeaderActions(): array
    {
        $status = fn () => $this->record->status;

        return [
            Action::make('submit')->label('Submit for verification')->icon('heroicon-o-paper-airplane')
                ->visible(fn () => $status()->isEditable() && auth()->user()->can('expenses.create'))
                ->requiresConfirmation()->modalDescription(__('The expense gets its number and can no longer be edited unless it is rejected.'))
                ->action(function () {
                    ExpenseResource::attempt(fn () => $this->service()->submit($this->record), 'Not submitted');
                    $this->done('Submitted for verification');
                }),

            Action::make('approve')->label('Approve & post')->icon('heroicon-o-check-badge')->color('success')
                ->visible(fn () => $status() === ExpenseStatus::PendingVerification && $this->canVerify())
                ->requiresConfirmation()->modalDescription(__('Posts the expense to the books. This cannot be edited afterwards; it can only be voided by a reversal.'))
                ->action(function () {
                    ExpenseResource::attempt(fn () => $this->service()->approve($this->record), 'Not approved');
                    $this->done('Expense approved and posted');
                }),

            Action::make('reject')->icon('heroicon-o-x-circle')->color('danger')
                ->visible(fn () => $status() === ExpenseStatus::PendingVerification && $this->canVerify())
                ->schema([Textarea::make('reason')->required()->maxLength(255)])
                ->action(function (array $data) {
                    ExpenseResource::attempt(fn () => $this->service()->reject($this->record, $data['reason']), 'Not rejected');
                    $this->done('Expense rejected');
                }),

            Action::make('pay')->label('Record payment')->icon('heroicon-o-banknotes')
                ->visible(fn () => $status() === ExpenseStatus::Approved && (float) $this->record->balanceDue() > 0 && auth()->user()->can('expenses.approve'))
                ->schema([
                    Select::make('account_id')->label('Paid from')->options(fn () => ExpenseResource::cashBankOptions())->required(),
                    TextInput::make('amount')->required()->numeric()->minValue(0.001)->default(fn () => $this->record->balanceDue()),
                    DatePicker::make('payment_date')->required()->default(now())->maxDate(now()),
                    TextInput::make('reference')->maxLength(60),
                ])
                ->action(function (array $data) {
                    ExpenseResource::attempt(fn () => $this->service()->recordPayment($this->record, (int) $data['account_id'], (string) $data['amount'], $data['payment_date'], $data['reference'] ?? null), 'Payment not recorded');
                    $this->done('Payment recorded');
                }),

            Action::make('void')->icon('heroicon-o-no-symbol')->color('danger')
                ->visible(fn () => $status() === ExpenseStatus::Approved && auth()->user()->can('expenses.approve'))
                ->requiresConfirmation()->modalDescription(__('Posts a reversal entry. The original stays in the books for audit.'))
                ->schema([Textarea::make('reason')->required()->maxLength(255)])
                ->action(function (array $data) {
                    ExpenseResource::attempt(fn () => $this->service()->void($this->record, $data['reason']), 'Not voided');
                    $this->done('Expense voided');
                }),

            EditAction::make(),
            DeleteAction::make()->using(fn () => ExpenseResource::attempt(fn () => $this->service()->deleteDraft($this->record) ?? true, 'Not deleted')),
        ];
    }
}
