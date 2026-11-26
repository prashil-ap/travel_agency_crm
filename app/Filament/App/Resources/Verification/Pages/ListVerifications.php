<?php

namespace App\Filament\App\Resources\Verification\Pages;

use App\Domain\Accounting\Models\PostingRequest;
use App\Filament\App\Resources\Verification\VerificationResource;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListVerifications extends ListRecords
{
    protected static string $resource = VerificationResource::class;

    public function getTabs(): array
    {
        $tab = fn (string $label, string $status) => Tab::make($label)->modifyQueryUsing(fn (Builder $query) => $query->where('status', $status));

        return [
            'pending' => $tab('Pending verification', 'pending')->badge(PostingRequest::where('status', 'pending')->count() ?: null)->badgeColor('warning'),
            'mine' => Tab::make('Submitted by me')->modifyQueryUsing(fn (Builder $query) => $query->where('created_by', auth()->id())),
            'approved' => $tab('Approved', 'approved'),
            'rejected' => $tab('Rejected', 'rejected'),
            'cancelled' => $tab('Withdrawn', 'cancelled'),
        ];
    }
}
