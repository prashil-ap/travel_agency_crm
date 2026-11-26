<?php

namespace App\Filament\App\Resources\Expenses\Pages;

use App\Domain\Expenses\Enums\ExpenseStatus;
use App\Domain\Expenses\Models\Expense;
use App\Filament\App\Resources\Expenses\ExpenseResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListExpenses extends ListRecords
{
    protected static string $resource = ExpenseResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('New expense')];
    }

    public function getTabs(): array
    {
        $tab = fn (string $label, ?ExpenseStatus $status) => Tab::make($label)
            ->modifyQueryUsing(fn (Builder $query) => $status ? $query->where('status', $status) : $query)
            ->badge($status ? (Expense::where('status', $status)->count() ?: null) : null);

        return [
            'all' => $tab('All', null),
            'draft' => $tab('Drafts', ExpenseStatus::Draft),
            'pending' => $tab('Pending verification', ExpenseStatus::PendingVerification),
            'approved' => $tab('Approved', ExpenseStatus::Approved),
            'rejected' => $tab('Rejected', ExpenseStatus::Rejected),
        ];
    }
}
