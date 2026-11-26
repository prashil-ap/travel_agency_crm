<?php

namespace App\Filament\App\Resources\Customers\RelationManagers;

use App\Domain\Parties\Models\Traveller;
use App\Filament\App\Support\Countries;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class TravellersRelationManager extends RelationManager
{
    protected static string $relationship = 'travellers';

    protected static ?string $title = 'Travellers';

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Traveller')->columns(3)->schema([
                Select::make('title')->options(['Mr' => 'Mr', 'Mrs' => 'Mrs', 'Ms' => 'Ms', 'Miss' => 'Miss', 'Mstr' => 'Mstr', 'Dr' => 'Dr']),
                TextInput::make('first_name')->required()->maxLength(100)->helperText(__('As printed in the passport')),
                TextInput::make('last_name')->required()->maxLength(100),
                DatePicker::make('date_of_birth')->maxDate(now()),
                Select::make('gender')->options(['male' => 'Male', 'female' => 'Female']),
                Select::make('nationality')->options(Countries::options())->searchable(),
                TextInput::make('phone')->tel()->maxLength(40),
                TextInput::make('email')->email()->maxLength(255),
                Toggle::make('is_authorised')->label('Authorised to travel on this account')->default(true),
            ]),
            Section::make('Passport')->columns(3)->description(__('Stored encrypted.'))->schema([
                TextInput::make('passport_number')->maxLength(20)->regex('/^[A-Za-z0-9]+$/')
                    ->dehydrateStateUsing(fn (?string $state) => $state ? strtoupper($state) : null),
                Select::make('passport_country')->label('Issuing country')->options(Countries::options())->searchable(),
                DatePicker::make('passport_expiry'),
            ]),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('first_name')
            ->columns([
                TextColumn::make('full_name')->label('Name')
                    ->state(fn (Traveller $record) => $record->full_name)
                    ->searchable(['first_name', 'last_name']),
                TextColumn::make('nationality')->formatStateUsing(fn ($state) => Countries::name($state))->placeholder('-'),
                TextColumn::make('passport')->label('Passport')->state(fn (Traveller $record) => $record->maskedPassport())->placeholder('-'),
                TextColumn::make('passport_expiry')->date()->placeholder('-')
                    ->color(fn (Traveller $record) => $record->passport_expiry && $record->passport_expiry->lt(now()->addMonths(6)) ? 'danger' : null)
                    ->tooltip(fn (Traveller $record) => $record->passport_expiry && $record->passport_expiry->lt(now()->addMonths(6)) ? 'Expires within 6 months' : null),
                IconColumn::make('is_authorised')->boolean()->label('Authorised'),
            ])
            ->headerActions([CreateAction::make()])
            ->recordActions([EditAction::make(), DeleteAction::make()]);
    }
}
