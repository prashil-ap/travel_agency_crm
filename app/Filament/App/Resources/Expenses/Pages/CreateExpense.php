<?php

namespace App\Filament\App\Resources\Expenses\Pages;

use App\Domain\Expenses\Services\ExpenseService;
use App\Filament\App\Resources\Expenses\ExpenseResource;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateExpense extends CreateRecord
{
    protected static string $resource = ExpenseResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        return ExpenseResource::attempt(fn () => app(ExpenseService::class)->saveDraft($data), 'Expense not saved');
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('view', ['record' => $this->record]);
    }
}
