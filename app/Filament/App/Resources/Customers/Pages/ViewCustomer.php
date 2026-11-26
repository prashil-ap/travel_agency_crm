<?php

namespace App\Filament\App\Resources\Customers\Pages;

use App\Domain\Audit\AuditLogger;
use App\Domain\Modules\Module;
use App\Domain\Modules\ModuleAccess;
use App\Domain\Parties\Enums\CreditStatus;
use App\Domain\Parties\Models\Customer;
use App\Domain\Parties\Services\CreditProfileService;
use App\Filament\App\Resources\Customers\CustomerResource;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\RestoreAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Auth\Access\AuthorizationException;

/** @property Customer $record */
class ViewCustomer extends ViewRecord
{
    protected static string $resource = CustomerResource::class;

    protected function getHeaderActions(): array
    {
        $credit = fn () => app(ModuleAccess::class)->enabled(Module::Credit);

        return [
            EditAction::make(),
            ActionGroup::make([
                Action::make('creditTerms')->label('Credit terms')->icon('heroicon-o-credit-card')
                    ->visible(fn () => $credit() && auth()->user()->can('credit.manage_limits'))
                    ->fillForm(fn () => [
                        'credit_enabled' => $this->record->credit_enabled,
                        'credit_limit' => $this->record->credit_limit,
                        'payment_terms_days' => $this->record->payment_terms_days,
                    ])
                    ->schema([
                        Toggle::make('credit_enabled')->label('Allow purchases on credit'),
                        TextInput::make('credit_limit')->numeric()->minValue(0)->step('0.001')->required()->prefix(fn () => $this->record->currency),
                        TextInput::make('payment_terms_days')->integer()->minValue(0)->maxValue(365)->required()->suffix('days'),
                    ])
                    ->action(fn (array $data) => $this->attempt('Credit terms updated', fn () => app(CreditProfileService::class)->updateTerms($this->record, $data))),
                Action::make('creditHold')->label('Hold / block credit')->icon('heroicon-o-pause-circle')->color('warning')
                    ->visible(fn () => $credit() && auth()->user()->can('credit.hold') && $this->record->credit_status === CreditStatus::Active)
                    ->schema([
                        Select::make('status')->options([CreditStatus::OnHold->value => 'On hold', CreditStatus::Blocked->value => 'Blocked'])->required(),
                        Textarea::make('reason')->required()->maxLength(255),
                    ])
                    ->action(fn (array $data) => $this->attempt('Credit placed on hold', fn () => app(CreditProfileService::class)->hold($this->record, CreditStatus::from($data['status']), $data['reason']))),
                Action::make('creditRelease')->label('Release credit hold')->icon('heroicon-o-play-circle')->color('success')
                    ->visible(fn () => $credit() && auth()->user()->can('credit.hold') && $this->record->credit_status !== CreditStatus::Active)
                    ->requiresConfirmation()
                    ->action(fn () => $this->attempt('Credit released', fn () => app(CreditProfileService::class)->release($this->record))),
            ])->label('Credit')->button()->color('gray')->icon('heroicon-o-banknotes'),
            DeleteAction::make()->after(fn () => app(AuditLogger::class)->log('customer.deleted', $this->record)),
            RestoreAction::make()->after(fn () => app(AuditLogger::class)->log('customer.restored', $this->record)),
        ];
    }

    private function attempt(string $success, \Closure $callback): void
    {
        try {
            $callback();
            Notification::make()->success()->title($success)->send();
        } catch (AuthorizationException|\InvalidArgumentException $e) {
            Notification::make()->danger()->title(__('Not allowed'))->body(__($e->getMessage()))->send();
        }
        $this->record->refresh();
    }
}
