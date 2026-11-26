<?php

namespace App\Filament\App\Resources\RecurringExpenses\Pages;

use App\Domain\Audit\AuditLogger;
use App\Filament\App\Resources\RecurringExpenses\RecurringExpenseResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageRecurringExpenses extends ManageRecords
{
    protected static string $resource = RecurringExpenseResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('New schedule')
            ->after(fn ($record) => app(AuditLogger::class)->log('recurring_expense.created', $record, null, $record->only(['name', 'amount', 'frequency'])))];
    }
}
