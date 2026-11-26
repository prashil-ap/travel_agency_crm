<?php

namespace App\Filament\Platform\Resources\Plans\Schemas;

use App\Domain\Modules\Module;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Validation\Rules\Unique;

class PlanForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Plan')->columns(2)->schema([
                TextInput::make('code')->required()->maxLength(40)->alphaDash()
                    ->unique(ignoreRecord: true, modifyRuleUsing: fn (Unique $rule) => $rule)
                    ->disabledOn('edit')->helperText(__('Permanent identifier, cannot be changed.')),
                TextInput::make('name')->required()->maxLength(255),
                Textarea::make('description')->columnSpanFull(),
            ]),
            Section::make('Pricing')->columns(3)->schema([
                TextInput::make('currency')->required()->length(3)->default('OMR'),
                TextInput::make('monthly_price')->required()->numeric()->minValue(0)->step('0.001')->default('0.000'),
                TextInput::make('annual_price')->required()->numeric()->minValue(0)->step('0.001')->default('0.000'),
                TextInput::make('trial_days')->required()->integer()->minValue(0)->maxValue(365)->default(14),
                TextInput::make('grace_days')->required()->integer()->minValue(0)->maxValue(90)->default(7),
            ]),
            Section::make('Limits')->description(__('Leave blank for unlimited.'))->columns(3)->schema([
                TextInput::make('max_users')->integer()->minValue(1),
                TextInput::make('max_branches')->integer()->minValue(1),
                TextInput::make('max_storage_mb')->label('Max storage (MB)')->integer()->minValue(1),
                Toggle::make('allows_custom_roles'),
                KeyValue::make('extra_limits')->columnSpanFull()->helperText(__('Other plan-specific limits.')),
            ]),
            Section::make('Modules')
                ->description('Core modules ('.implode(', ', array_map(fn (Module $m) => $m->label(), Module::core())).') are always included. Required dependencies are added automatically on save.')
                ->schema([
                    CheckboxList::make('modules')->label('Optional modules')
                        ->options(Module::optionalOptions())
                        ->descriptions(collect(Module::optional())->mapWithKeys(fn (Module $m) => [$m->value => $m->description()])->all())
                        ->columns(2)->bulkToggleable()
                        ->dehydrated(false), // saved by the page via Plan::syncModules()
                ]),
            Section::make('Visibility')->columns(3)->schema([
                Toggle::make('is_active')->default(true),
                Toggle::make('is_public')->default(true),
                TextInput::make('sort_order')->integer()->default(0),
            ]),
        ]);
    }
}
