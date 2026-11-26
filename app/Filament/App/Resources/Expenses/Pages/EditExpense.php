<?php

namespace App\Filament\App\Resources\Expenses\Pages;

use App\Domain\Expenses\Services\ExpenseService;
use App\Filament\App\Resources\Expenses\ExpenseResource;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditExpense extends EditRecord
{
    protected static string $resource = ExpenseResource::class;

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['payment_method'] = $this->record->payment_method->value;

        return $data;
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        return ExpenseResource::attempt(fn () => app(ExpenseService::class)->saveDraft($data, $record), 'Expense not saved');
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('view', ['record' => $this->record]);
    }
}
