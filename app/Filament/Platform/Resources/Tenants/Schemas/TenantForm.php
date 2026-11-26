<?php

namespace App\Filament\Platform\Resources\Tenants\Schemas;

use App\Domain\Platform\Models\Plan;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class TenantForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Organisation')->columns(2)->schema(self::profileFields()),

            Section::make('Subscription')->visibleOn('create')->schema([
                Select::make('plan_id')->label('Trial plan')->required()
                    ->options(fn () => Plan::where('is_active', true)->orderBy('sort_order')->pluck('name', 'id'))
                    ->helperText(__('The tenant starts on a free trial of this plan.')),
            ]),

            Section::make('Organisation admin')->visibleOn('create')->columns(2)->schema([
                TextInput::make('owner_name')->required()->maxLength(255),
                TextInput::make('owner_email')->required()->email()->maxLength(255)
                    ->helperText(__('Existing users are linked; new users are created.')),
                TextInput::make('owner_password')->password()->revealable()->minLength(12)->maxLength(255)
                    ->helperText(__('Temporary password for new users. Leave blank to generate a random one (password reset needed).')),
            ]),
        ]);
    }

    /** @return array<int, \Filament\Forms\Components\Field> */
    public static function profileFields(): array
    {
        return [
            TextInput::make('name')->required()->maxLength(255),
            TextInput::make('slug')->maxLength(64)->alphaDash()->unique(ignoreRecord: true)
                ->disabledOn('edit')->helperText(__('Used in the workspace URL. Generated from the name if blank.')),
            TextInput::make('legal_name')->maxLength(255),
            Select::make('country_code')->label('Country')->required()->default('OM')->options([
                'OM' => 'Oman', 'AE' => 'United Arab Emirates', 'SA' => 'Saudi Arabia',
                'QA' => 'Qatar', 'BH' => 'Bahrain', 'KW' => 'Kuwait',
            ]),
            Select::make('timezone')->required()->default('Asia/Muscat')->searchable()
                ->options(fn () => array_combine(timezone_identifiers_list(), timezone_identifiers_list())),
            TextInput::make('base_currency')->required()->length(3)->default('OMR'),
            Select::make('default_locale')->required()->default('en')->options(['en' => 'English', 'ar' => 'العربية']),
        ];
    }
}
