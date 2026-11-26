<?php

namespace App\Filament\App\Resources\ServiceCategories;

use App\Domain\MasterData\Models\ServiceCategory;
use App\Domain\Modules\Module;
use App\Filament\App\Resources\ServiceCategories\Pages\ManageServiceCategories;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Validation\Rules\Unique;
use UnitEnum;

class ServiceCategoryResource extends Resource
{
    use \App\Filament\Shared\TranslatesResourceLabels;

    protected static ?string $model = ServiceCategory::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTag;

    protected static string|UnitEnum|null $navigationGroup = 'Configuration';

    protected static ?int $navigationSort = 11;

    protected static ?string $navigationLabel = 'Service categories';

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(2)->components([
            TextInput::make('name')->required()->maxLength(255),
            TextInput::make('code')->required()->maxLength(40)->alphaDash()
                ->unique(ignoreRecord: true, modifyRuleUsing: fn (Unique $rule) => $rule->where('tenant_id', app(\App\Domain\Tenancy\TenantContext::class)->id()))
                ->disabled(fn (?ServiceCategory $record) => (bool) $record?->is_system),
            Select::make('module')->options(collect(Module::cases())->mapWithKeys(fn (Module $m) => [$m->value => $m->label()]))
                ->placeholder(__('Always available'))
                ->helperText(__('Category is hidden while its module is disabled.'))
                ->disabled(fn (?ServiceCategory $record) => (bool) $record?->is_system),
            TextInput::make('sort_order')->integer()->default(0),
            Toggle::make('is_active')->default(true),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('sort_order')
            ->columns([
                TextColumn::make('name')->searchable(),
                TextColumn::make('code')->badge()->color('gray'),
                TextColumn::make('module')->formatStateUsing(fn (?Module $state) => $state?->label())->placeholder(__('Always available')),
                IconColumn::make('is_system')->label('Default')->boolean(),
                IconColumn::make('is_active')->label('Active')->boolean(),
            ])
            ->recordActions([EditAction::make(), DeleteAction::make()]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageServiceCategories::route('/')];
    }
}
