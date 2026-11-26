<?php

namespace App\Filament\App\Resources\Bookings\RelationManagers;

use App\Domain\Flights\Enums\PassengerType;
use App\Domain\Flights\Exceptions\BookingRuleViolation;
use App\Domain\Flights\Models\Booking;
use App\Domain\Flights\Models\BookingPassenger;
use App\Domain\Flights\Services\BookingService;
use App\Domain\Parties\Models\Traveller;
use App\Filament\App\Support\Countries;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Gate;

/** @property Booking $ownerRecord */
class PassengersRelationManager extends RelationManager
{
    protected static string $relationship = 'passengers';

    protected static ?string $title = 'Passengers';

    private function fields(bool $withTraveller): array
    {
        return [
            Section::make()->columns(3)->schema(array_values(array_filter([
                $withTraveller ? Select::make('traveller_id')->label('From saved travellers')->columnSpanFull()
                    ->options(fn () => Traveller::where('customer_id', $this->getOwnerRecord()->customer_id)->get()
                        ->mapWithKeys(fn (Traveller $t) => [$t->id => $t->full_name]))
                    ->helperText(__('Optional. Leave the fields below blank to copy them from the saved traveller.')) : null,
                Select::make('passenger_type')->options(collect(PassengerType::cases())->mapWithKeys(fn ($c) => [$c->value => $c->label()]))
                    ->default('adult')->required(),
                Select::make('title')->options(['Mr' => 'Mr', 'Mrs' => 'Mrs', 'Ms' => 'Ms', 'Miss' => 'Miss', 'Mstr' => 'Mstr', 'Dr' => 'Dr']),
                DatePicker::make('date_of_birth')->maxDate(now()),
                TextInput::make('first_name')->maxLength(100)->helperText(__('As in passport'))
                    ->required(fn ($get) => $withTraveller ? ! $get('traveller_id') : true),
                TextInput::make('last_name')->maxLength(100)->required(fn ($get) => $withTraveller ? ! $get('traveller_id') : true),
                Select::make('nationality')->options(Countries::options())->searchable(),
                TextInput::make('passport_number')->maxLength(20)->regex('/^[A-Za-z0-9]+$/'),
                DatePicker::make('passport_expiry'),
                TextInput::make('phone')->tel()->maxLength(40),
                TextInput::make('email')->email()->maxLength(255),
            ]))),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->withCount('tickets'))
            ->columns([
                TextColumn::make('name')->label('Name (as ticketed)')->state(fn (BookingPassenger $record) => $record->ticketName()),
                TextColumn::make('passenger_type')->badge()->formatStateUsing(fn (PassengerType $state) => $state->label()),
                TextColumn::make('nationality')->formatStateUsing(fn ($state) => Countries::name($state))->placeholder('-'),
                TextColumn::make('passport')->state(fn (BookingPassenger $record) => $record->passport_number
                    ? str_repeat('*', max(0, strlen($record->passport_number) - 4)).substr($record->passport_number, -4) : null)->placeholder('-'),
                TextColumn::make('passport_expiry')->date()->placeholder('-')
                    ->color(fn (BookingPassenger $record) => $record->passport_expiry?->lt(now()->addMonths(6)) ? 'danger' : null),
                TextColumn::make('tickets_count')->label('Tickets'),
            ])
            ->headerActions([
                Action::make('addPassenger')->label('Add passenger')->icon('heroicon-o-user-plus')
                    ->visible(fn () => Gate::allows('update', $this->getOwnerRecord()))
                    ->schema($this->fields(true))
                    ->action(function (array $data) {
                        try {
                            app(BookingService::class)->addPassenger($this->getOwnerRecord(), $data);
                            Notification::make()->success()->title(__('Passenger added'))->send();
                        } catch (BookingRuleViolation $e) {
                            Notification::make()->danger()->title(__('Cannot add passenger'))->body(__($e->getMessage()))->send();
                        }
                    }),
            ])
            ->recordActions([
                EditAction::make()->schema($this->fields(false))
                    ->visible(fn (BookingPassenger $record) => Gate::allows('update', $record) && $record->tickets_count === 0),
                Action::make('remove')->color('danger')->icon('heroicon-o-trash')
                    ->visible(fn (BookingPassenger $record) => Gate::allows('delete', $record))
                    ->requiresConfirmation()
                    ->action(function (BookingPassenger $record) {
                        try {
                            app(BookingService::class)->removePassenger($record);
                        } catch (BookingRuleViolation $e) {
                            Notification::make()->danger()->title(__('Cannot remove'))->body(__($e->getMessage()))->send();
                        }
                    }),
            ]);
    }
}
