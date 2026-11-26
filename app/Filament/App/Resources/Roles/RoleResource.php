<?php

namespace App\Filament\App\Resources\Roles;

use App\Domain\Modules\Concerns\RequiresModule;
use App\Domain\Modules\Module;
use App\Domain\Modules\ModuleAccess;
use App\Domain\Staff\Models\Role;
use App\Domain\Staff\PermissionRegistry;
use App\Filament\App\Resources\Roles\Pages\CreateRole;
use App\Filament\App\Resources\Roles\Pages\EditRole;
use App\Filament\App\Resources\Roles\Pages\ListRoles;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use UnitEnum;

class RoleResource extends Resource
{
    use \App\Filament\Shared\TranslatesResourceLabels;

    use RequiresModule;

    protected static ?string $model = Role::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedKey;

    protected static string|UnitEnum|null $navigationGroup = 'Management';

    protected static ?int $navigationSort = 2;

    protected static ?string $navigationLabel = 'Roles & permissions';

    protected static ?string $slug = 'roles';

    public static function requiredModule(): Module
    {
        return Module::Staff;
    }

    /** Roles are not BelongsToTenant (spatie loads them outside any tenant), so scope explicitly. */
    public static function getEloquentQuery(): \Illuminate\Database\Eloquent\Builder
    {
        return parent::getEloquentQuery()->forCurrentTenant();
    }

    public static function canViewAny(): bool
    {
        return (bool) auth()->user()?->can('roles.manage');
    }

    public static function canCreate(): bool
    {
        return static::canViewAny() && (bool) app(\App\Domain\Tenancy\TenantContext::class)->get()?->currentSubscription?->plan?->allows_custom_roles;
    }

    public static function canEdit(Model $record): bool
    {
        return static::canViewAny();
    }

    public static function canDelete(Model $record): bool
    {
        return static::canViewAny() && ! $record->is_system;
    }

    /** Permission groups shown in the editor: only modules currently enabled for the tenant. */
    public static function permissionGroups(): array
    {
        $access = app(ModuleAccess::class);

        return PermissionRegistry::grouped(fn (Module $m) => $access->enabled($m));
    }

    public static function groupField(string $group): string
    {
        return 'permission_groups.'.Str::slug($group, '_');
    }

    public static function form(Schema $schema): Schema
    {
        $sections = [];
        foreach (static::permissionGroups() as $group => $options) {
            $sections[] = Section::make($group)->collapsible()->compact()->schema([
                CheckboxList::make(static::groupField($group))->hiddenLabel()->options($options)->columns(3)->bulkToggleable(),
            ]);
        }

        return $schema->components([
            Section::make('Role')->columns(2)->schema([
                TextInput::make('name')->required()->maxLength(120)
                    ->disabled(fn (?Role $record) => (bool) $record?->is_system)
                    ->helperText(fn (?Role $record) => $record?->is_system ? 'Default role names cannot be changed.' : null),
                TextInput::make('description')->maxLength(255),
            ]),
            ...$sections,
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('is_system', 'desc')
            ->columns([
                TextColumn::make('name')->searchable()->description(fn (Role $record) => $record->description),
                IconColumn::make('is_system')->label('Default')->boolean(),
                TextColumn::make('permissions_count')->counts('permissions')->label('Permissions'),
                TextColumn::make('users_count')->counts('users')->label('Staff'),
            ])
            ->recordActions([EditAction::make()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListRoles::route('/'),
            'create' => CreateRole::route('/create'),
            'edit' => EditRole::route('/{record}/edit'),
        ];
    }
}
