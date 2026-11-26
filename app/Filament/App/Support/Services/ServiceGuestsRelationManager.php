<?php

namespace App\Filament\App\Support\Services;

use App\Domain\Parties\Models\Traveller;
use App\Domain\TravelServices\Models\ServiceBooking;
use App\Domain\TravelServices\Models\ServiceBookingGuest;
use App\Domain\TravelServices\Services\ServiceBookingService;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Gate;

/** @property ServiceBooking $ownerRecord */
class ServiceGuestsRelationManager extends RelationManager
{
    protected static string $relationship = 'guests';

    protected static ?string $title = 'Guests / travellers';

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('full_name')->label('Name'),
                TextColumn::make('guest_type')->badge(),
                TextColumn::make('traveller_id')->label('Saved traveller')->formatStateUsing(fn ($state) => $state ? 'Yes' : '-'),
            ])
            ->headerActions([
                Action::make('addGuest')->label('Add guest')->icon('heroicon-o-user-plus')
                    ->visible(fn () => Gate::allows('update', $this->getOwnerRecord()))
                    ->schema([
                        Select::make('traveller_id')->label('From saved travellers')
                            ->options(fn () => Traveller::where('customer_id', $this->getOwnerRecord()->customer_id)->get()->mapWithKeys(fn ($t) => [$t->id => $t->full_name])),
                        TextInput::make('full_name')->maxLength(255)->required(fn ($get) => ! $get('traveller_id')),
                        Select::make('guest_type')->options(['adult' => 'Adult', 'child' => 'Child', 'infant' => 'Infant'])->default('adult')->required(),
                    ])
                    ->action(function (array $data) {
                        ServicePages::attempt(fn () => app(ServiceBookingService::class)->addGuest($this->getOwnerRecord(), $data));
                        Notification::make()->success()->title(__('Guest added'))->send();
                    }),
            ])
            ->recordActions([
                Action::make('remove')->icon('heroicon-o-trash')->color('danger')
                    ->visible(fn (ServiceBookingGuest $record) => Gate::allows('delete', $record))
                    ->requiresConfirmation()
                    ->action(fn (ServiceBookingGuest $record) => $record->delete()),
            ]);
    }
}
