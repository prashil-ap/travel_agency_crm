<?php

namespace App\Filament\App\Resources\Staff;

use App\Domain\Modules\Concerns\RequiresModule;
use App\Domain\Modules\Module;
use App\Domain\Staff\Models\Role;
use App\Domain\Tenancy\TenantContext;
use App\Filament\App\Resources\Staff\Pages\CreateStaff;
use App\Filament\App\Resources\Staff\Pages\EditStaff;
use App\Filament\App\Resources\Staff\Pages\ListStaff;
use App\Models\User;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/** Staff = users with a membership in the current tenant. Global user fields are read-only here. */
class StaffResource extends Resource
{
    use \App\Filament\Shared\TranslatesResourceLabels;

    use RequiresModule;

    protected static ?string $model = User::class;

    /**
     * Filament's automatic tenant scoping also auto-attaches every newly created User to the
     * current tenant, which would bypass StaffService (limits, roles, audit). Scope manually instead.
     */
    protected static bool $isScopedToTenant = false;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->whereHas('tenants', fn (Builder $query) => $query->whereKey(app(TenantContext::class)->getOrFail()->getKey()));
    }

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUsers;

    protected static string|UnitEnum|null $navigationGroup = 'Management';

    protected static ?int $navigationSort = 1;

    protected static ?string $navigationLabel = 'Staff';

    protected static ?string $modelLabel = 'staff member';

    protected static ?string $pluralModelLabel = 'staff';

    protected static ?string $slug = 'staff';

    public static function requiredModule(): Module
    {
        return Module::Staff;
    }

    public static function canViewAny(): bool
    {
        return (bool) auth()->user()?->can('staff.view');
    }

    public static function canCreate(): bool
    {
        return (bool) auth()->user()?->can('staff.manage');
    }

    public static function canEdit(Model $record): bool
    {
        return (bool) auth()->user()?->can('staff.manage');
    }

    public static function canDelete(Model $record): bool
    {
        return false; // memberships are deactivated, never deleted (audit history)
    }

    public static function roleOptions(): array
    {
        return Role::forCurrentTenant()->orderByDesc('is_system')->orderBy('name')->pluck('name', 'id')->all();
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Staff member')->columns(2)->visibleOn('create')->schema([
                TextInput::make('name')->required()->maxLength(255),
                TextInput::make('email')->required()->email()->maxLength(255)
                    ->helperText(__('If this person already has an account, it is linked to your organisation.')),
                TextInput::make('password')->label('Temporary password')->password()->revealable()->minLength(12)->maxLength(255)
                    ->helperText(__('For new accounts only. Leave blank to generate one (password reset needed).')),
            ]),
            Section::make('Roles')->schema([
                CheckboxList::make('role_ids')->label('')->options(fn () => static::roleOptions())
                    ->descriptions(fn () => Role::forCurrentTenant()->pluck('description', 'id')->filter()->all())
                    ->required()->columns(2),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        $tenantId = fn () => app(TenantContext::class)->id();

        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['roles' => fn ($q) => $q->where('roles.tenant_id', $tenantId())]))
            ->columns([
                TextColumn::make('name')->searchable()->sortable(),
                TextColumn::make('email')->searchable(),
                TextColumn::make('roles.name')->badge()->label('Roles'),
                IconColumn::make('membership_active')->label('Active')->boolean()
                    ->state(fn (User $record) => (bool) $record->tenants()->whereKey($tenantId())->first()?->pivot->is_active),
            ])
            ->filters([
                TernaryFilter::make('active')
                    ->queries(
                        true: fn (Builder $query) => $query->whereHas('tenants', fn ($q) => $q->whereKey($tenantId())->where('tenant_user.is_active', true)),
                        false: fn (Builder $query) => $query->whereHas('tenants', fn ($q) => $q->whereKey($tenantId())->where('tenant_user.is_active', false)),
                    ),
            ])
            ->recordActions([EditAction::make()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListStaff::route('/'),
            'create' => CreateStaff::route('/create'),
            'edit' => EditStaff::route('/{record}/edit'),
        ];
    }
}
