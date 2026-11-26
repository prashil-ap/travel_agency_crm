<?php

namespace App\Filament\Platform\Resources\AuditLogs;

use App\Domain\Platform\Models\PlatformAuditLog;
use App\Filament\Platform\Resources\AuditLogs\Pages\ListAuditLogs;
use BackedEnum;
use Filament\Infolists\Components\KeyValueEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Actions\ViewAction;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Forms\Components\DatePicker;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class AuditLogResource extends Resource
{
    use \App\Filament\Shared\TranslatesResourceLabels;

    protected static ?string $model = PlatformAuditLog::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShieldCheck;

    protected static string|\UnitEnum|null $navigationGroup = 'Governance';

    protected static ?string $navigationLabel = 'Audit logs';

    protected static ?int $navigationSort = 90;

    public static function infolist(Schema $schema): Schema
    {
        return $schema->columns(2)->components([
            TextEntry::make('created_at')->dateTime(),
            TextEntry::make('action'),
            TextEntry::make('user.name')->label('User')->placeholder(__('System')),
            TextEntry::make('tenant.name')->label('Tenant')->placeholder('-'),
            TextEntry::make('subject_type')->placeholder('-'),
            TextEntry::make('subject_id')->placeholder('-'),
            TextEntry::make('ip_address')->placeholder('-'),
            TextEntry::make('user_agent')->placeholder('-'),
            KeyValueEntry::make('properties')->columnSpanFull()
                ->state(fn ($record) => collect($record->properties ?? [])->map(fn ($v) => is_scalar($v) ? (string) $v : json_encode($v))->all()),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['user', 'tenant']))
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('created_at')->dateTime()->sortable(),
                TextColumn::make('action')->badge()->searchable(),
                TextColumn::make('user.name')->label('User')->placeholder(__('System')),
                TextColumn::make('tenant.name')->label('Tenant')->placeholder('-')->searchable(),
                TextColumn::make('ip_address')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('tenant')->relationship('tenant', 'name')->searchable(),
                Filter::make('created_at')->schema([DatePicker::make('from'), DatePicker::make('until')])
                    ->query(fn (Builder $q, array $data) => $q
                        ->when($data['from'] ?? null, fn ($q, $d) => $q->whereDate('created_at', '>=', $d))
                        ->when($data['until'] ?? null, fn ($q, $d) => $q->whereDate('created_at', '<=', $d))),
            ])
            ->recordActions([ViewAction::make()]);
    }

    public static function getPages(): array
    {
        return ['index' => ListAuditLogs::route('/')];
    }
}
