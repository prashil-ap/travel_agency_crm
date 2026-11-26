<?php

namespace App\Filament\App\Resources\Accounts\Pages;

use App\Domain\Audit\AuditLogger;
use App\Filament\App\Resources\Accounts\AccountResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageAccounts extends ManageRecords
{
    protected static string $resource = AccountResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('New account')
            ->after(fn ($record) => app(AuditLogger::class)->log('accounting.account_created', $record, null, $record->only(['code', 'name', 'type'])))];
    }
}
