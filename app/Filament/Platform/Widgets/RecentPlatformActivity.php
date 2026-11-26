<?php

namespace App\Filament\Platform\Widgets;

use App\Domain\Platform\Models\PlatformAuditLog;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

class RecentPlatformActivity extends TableWidget
{
    protected static ?int $sort = 3;

    protected int|string|array $columnSpan = 'full';

    protected static ?string $heading = 'Recent platform activity';

    public static function canView(): bool
    {
        return (bool) auth()->user()?->hasPlatformAbility('audit.view');
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(PlatformAuditLog::query()->with(['user', 'tenant'])->latest('created_at')->limit(10))
            ->paginated(false)
            ->columns([
                TextColumn::make('created_at')->since(),
                TextColumn::make('action')->badge(),
                TextColumn::make('tenant.name')->placeholder('-'),
                TextColumn::make('user.name')->placeholder(__('System')),
            ]);
    }
}
