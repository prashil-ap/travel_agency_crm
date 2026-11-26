<?php

namespace App\Filament\App\Resources\Bookings\RelationManagers;

use App\Domain\Flights\Enums\TicketStatus;
use App\Domain\Flights\Enums\TravelClass;
use App\Domain\Flights\Exceptions\BookingRuleViolation;
use App\Domain\Flights\Models\Booking;
use App\Domain\Flights\Models\Ticket;
use App\Domain\Flights\Services\TicketService;
use App\Domain\MasterData\Exceptions\MissingExchangeRate;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Section;
use Filament\Support\Exceptions\Halt;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;

/** @property Booking $ownerRecord */
class TicketsRelationManager extends RelationManager
{
    protected static string $relationship = 'tickets';

    protected static ?string $title = 'Tickets';

    public function isReadOnly(): bool
    {
        return false;
    }

    public function table(Table $table): Table
    {
        $can = fn (string $p) => (bool) auth()->user()?->can($p);
        $issued = fn (Ticket $record) => $record->status === TicketStatus::Issued;

        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['passenger', 'airline', 'originalTicket', 'segments.departureAirport', 'segments.arrivalAirport']))
            ->defaultSort('id')
            ->columns([
                TextColumn::make('ticket_number')->weight('bold')->copyable()
                    ->description(fn (Ticket $record) => $record->original_ticket_id ? 'Reissue of '.$record->originalTicket?->ticket_number : null),
                TextColumn::make('passenger')->state(fn (Ticket $record) => $record->passenger->ticketName()),
                TextColumn::make('airline.iata_code')->label('Airline'),
                TextColumn::make('routing')->state(fn (Ticket $record) => $record->routing()),
                TextColumn::make('travel_date')->label('Departs')->state(fn (Ticket $record) => $record->segments->first()?->departure_at?->format('d M Y H:i')),
                TextColumn::make('travel_class')->formatStateUsing(fn (TravelClass $state) => $state->label())->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('selling_price')->label('Sell')->formatStateUsing(fn ($state, Ticket $record) => "{$record->currency} {$state}"),
                TextColumn::make('purchase_cost')->label('Cost')->formatStateUsing(fn ($state, Ticket $record) => "{$record->currency} {$state}"),
                TextColumn::make('profit_base')->label('Profit (base)'),
                TextColumn::make('status')->badge()
                    ->formatStateUsing(fn (TicketStatus $state) => $state->label())->color(fn (TicketStatus $state) => $state->color()),
                \Filament\Tables\Columns\IconColumn::make('financially_posted_at')->label('Posted')->boolean()
                    ->state(fn (Ticket $record) => $record->isPosted()),
            ])
            ->headerActions([
                Action::make('issue')->label('Add ticket')->icon('heroicon-o-plus')
                    ->visible(fn () => $can('bookings.create'))
                    ->disabled(fn () => ! $this->getOwnerRecord()->passengers()->exists())
                    ->tooltip(fn () => $this->getOwnerRecord()->passengers()->exists() ? null : 'Add a passenger first')
                    ->modalWidth('7xl')
                    ->schema(fn () => [...TicketForm::details($this->getOwnerRecord()), TicketForm::segments()])
                    ->action(fn (array $data) => $this->run('Ticket added', fn (TicketService $s) => $s->issue(
                        $this->getOwnerRecord(), $data, $data['segments'] ?? [],
                    ))),
            ])
            ->recordActions([
                ActionGroup::make([
                    Action::make('edit')->icon('heroicon-o-pencil-square')
                        ->visible(fn (Ticket $record) => $can('bookings.update') && $issued($record) && ! $record->isPosted())
                        ->modalWidth('7xl')
                        ->fillForm(fn (Ticket $record) => [
                            ...$record->only(['passenger_id', 'airline_id', 'ticket_number', 'travel_class', 'baggage_allowance', 'fare_basis', 'currency', 'purchase_cost', 'selling_price', 'notes']),
                            'issue_date' => $record->issue_date->toDateString(),
                            'travel_class' => $record->travel_class->value,
                            'segments' => TicketForm::segmentState($record),
                        ])
                        ->schema(fn () => [...TicketForm::details($this->getOwnerRecord()), TicketForm::segments()])
                        ->action(fn (Ticket $record, array $data) => $this->run('Ticket updated', fn (TicketService $s) => $s->update($record, $data, $data['segments'] ?? null))),

                    Action::make('dateChange')->label('Date change')->icon('heroicon-o-calendar-days')
                        ->visible(fn (Ticket $record) => $can('bookings.reissue') && $issued($record))
                        ->modalWidth('7xl')
                        ->fillForm(fn (Ticket $record) => ['segments' => TicketForm::segmentState($record)])
                        ->schema([TicketForm::segments(), ...TicketForm::charges()])
                        ->action(fn (Ticket $record, array $data) => $this->run('Date change recorded', fn (TicketService $s) => $s->changeDate(
                            $record, $data['segments'], $data['reason'], $data['supplier_charge'] ?? '0', $data['customer_charge'] ?? '0',
                        ))),

                    Action::make('reissue')->icon('heroicon-o-arrow-path')
                        ->visible(fn (Ticket $record) => $can('bookings.reissue') && $issued($record))
                        ->modalWidth('7xl')
                        ->modalDescription(__('Records a new ticket number. The fare carries over; enter the fare difference and fees as charges.'))
                        ->fillForm(fn (Ticket $record) => ['segments' => TicketForm::segmentState($record), 'travel_class' => $record->travel_class->value, 'baggage_allowance' => $record->baggage_allowance])
                        ->schema([
                            Section::make('New ticket')->columns(3)->schema([
                                TextInput::make('ticket_number')->label('New ticket number')->required()->maxLength(20),
                                DatePicker::make('issue_date')->default(now())->required()->maxDate(now()),
                                Select::make('travel_class')->options(collect(TravelClass::cases())->mapWithKeys(fn ($c) => [$c->value => $c->label()]))->required(),
                                TextInput::make('baggage_allowance')->maxLength(60),
                            ]),
                            TicketForm::segments(),
                            ...TicketForm::charges(),
                        ])
                        ->action(fn (Ticket $record, array $data) => $this->run('Ticket reissued', fn (TicketService $s) => $s->reissue(
                            $record, $data, $data['segments'], $data['reason'], $data['supplier_charge'] ?? '0', $data['customer_charge'] ?? '0',
                        ))),

                    Action::make('cancel')->icon('heroicon-o-x-circle')->color('warning')
                        ->visible(fn (Ticket $record) => $can('bookings.cancel') && $issued($record))
                        ->schema(TicketForm::charges())
                        ->modalDescription(__('Cancels the ticket. Record any supplier penalty and the fee charged to the customer. Refunds are recorded separately.'))
                        ->action(fn (Ticket $record, array $data) => $this->run('Ticket cancelled', fn (TicketService $s) => $s->cancel(
                            $record, $data['reason'], $data['supplier_charge'] ?? '0', $data['customer_charge'] ?? '0',
                        ))),

                    Action::make('refund')->icon('heroicon-o-receipt-refund')->color('warning')
                        ->visible(fn (Ticket $record) => $can('bookings.refund') && in_array($record->status, [TicketStatus::Issued, TicketStatus::Cancelled], true))
                        ->schema(TicketForm::charges(refunds: true))
                        ->action(fn (Ticket $record, array $data) => $this->run('Refund recorded', fn (TicketService $s) => $s->refund(
                            $record, $data['reason'], $data['supplier_refund'] ?? '0', $data['customer_refund'] ?? '0', $data['supplier_charge'] ?? '0', $data['customer_charge'] ?? '0',
                        ))),

                    Action::make('void')->icon('heroicon-o-no-symbol')->color('danger')
                        ->visible(fn (Ticket $record) => $can('bookings.cancel') && $issued($record) && ! $record->isPosted())
                        ->requiresConfirmation()
                        ->modalDescription(__('Use only for tickets voided with the airline/supplier (same day). The ticket will not count in sales or costs.'))
                        ->schema([Textarea::make('reason')->required()->maxLength(255)])
                        ->action(fn (Ticket $record, array $data) => $this->run('Ticket voided', fn (TicketService $s) => $s->void($record, $data['reason']))),
                ]),
            ]);
    }

    private function run(string $success, Closure $callback): void
    {
        try {
            app()->call($callback);
            Notification::make()->success()->title($success)->send();
        } catch (BookingRuleViolation|MissingExchangeRate|AuthorizationException|\App\Domain\Accounting\Exceptions\PostingRejected $e) {
            Notification::make()->danger()->title(__('Not saved'))->body(__($e->getMessage()))->send();

            throw new Halt;
        }

        $this->dispatch('$refresh');
    }
}
