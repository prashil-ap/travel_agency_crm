<?php

namespace App\Filament\Platform\Resources\Tenants\Pages;

use App\Domain\Platform\Enums\BillingInterval;
use App\Domain\Platform\Enums\PaymentMethod;
use App\Domain\Platform\Enums\SubscriptionStatus;
use App\Domain\Platform\Models\Plan;
use App\Domain\Platform\Services\SubscriptionService;
use App\Domain\Platform\Services\TenantAdministration;
use App\Domain\Tenancy\Enums\TenantStatus;
use App\Domain\Tenancy\Models\Tenant;
use App\Filament\Platform\Resources\Tenants\TenantResource;
use Closure;
use DomainException;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Facades\Gate;

/** @property Tenant $record */
class ViewTenant extends ViewRecord
{
    protected static string $resource = TenantResource::class;

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make(),
            ActionGroup::make($this->subscriptionActions())->label('Subscription')->button()->icon('heroicon-o-credit-card'),
            ActionGroup::make($this->accountActions())->label('Account')->button()->color('gray')->icon('heroicon-o-building-office-2'),
        ];
    }

    private function subscriptionActions(): array
    {
        $sub = fn () => $this->record->currentSubscription()->first();
        $can = fn () => Gate::allows('manageSubscription', $this->record);
        $plans = fn () => Plan::where('is_active', true)->orderBy('sort_order')->pluck('name', 'id');

        return [
            Action::make('activate')->label('Activate paid plan')->icon('heroicon-o-check-badge')
                ->visible($can)
                ->schema([
                    Select::make('plan_id')->label('Plan')->options($plans)->required(),
                    Select::make('interval')->options(self::enumOptions(BillingInterval::class))->required()->default('monthly'),
                    DatePicker::make('starts_at')->default(now())->required(),
                ])
                ->requiresConfirmation()
                ->modalDescription(__('Starts a new subscription period. The current subscription is closed and kept in history.'))
                ->action(fn (array $data) => $this->attempt('Subscription activated', fn (SubscriptionService $s) => $s->activate(
                    $this->record, Plan::findOrFail($data['plan_id']), BillingInterval::from($data['interval']), \Illuminate\Support\Carbon::parse($data['starts_at']),
                ))),

            Action::make('renew')->icon('heroicon-o-arrow-path')
                ->visible(fn () => $can() && $sub()?->status !== SubscriptionStatus::Suspended && $sub())
                ->requiresConfirmation()
                ->modalDescription(__('Extends the subscription by one billing period.'))
                ->action(fn () => $this->attempt('Subscription renewed', fn (SubscriptionService $s) => $s->renew($sub()))),

            Action::make('changePlan')->label('Upgrade / downgrade')->icon('heroicon-o-arrows-up-down')
                ->visible(fn () => $can() && $sub())
                ->schema([
                    Select::make('plan_id')->label('New plan')->options($plans)->required(),
                    Select::make('interval')->options(self::enumOptions(BillingInterval::class))->placeholder(__('Keep current')),
                ])
                ->action(fn (array $data) => $this->attempt('Plan changed', fn (SubscriptionService $s) => $s->changePlan(
                    $sub(), Plan::findOrFail($data['plan_id']), isset($data['interval']) ? BillingInterval::from($data['interval']) : null,
                ))),

            Action::make('recordPayment')->label('Record payment')->icon('heroicon-o-banknotes')
                ->visible(fn () => Gate::allows('recordPayment', $this->record) && $sub())
                ->schema([
                    TextInput::make('amount')->required()->numeric()->minValue(0.001)->step('0.001')
                        ->default(fn () => $sub()?->plan->priceFor($sub()->billing_interval)),
                    DatePicker::make('paid_on')->required()->default(now())->maxDate(now()),
                    Select::make('method')->options(self::enumOptions(PaymentMethod::class))->required(),
                    TextInput::make('reference')->maxLength(255),
                    DatePicker::make('period_start'),
                    DatePicker::make('period_end')->afterOrEqual('period_start'),
                    Textarea::make('notes'),
                    Toggle::make('renew')->label('Also renew the subscription for one period')
                        ->visible(fn () => Gate::allows('manageSubscription', $this->record)),
                ])
                ->action(fn (array $data) => $this->attempt('Payment recorded', fn (SubscriptionService $s) => $s->recordPayment(
                    $sub(), $data, (bool) ($data['renew'] ?? false),
                ))),

            Action::make('suspendSubscription')->label('Suspend subscription')->icon('heroicon-o-pause-circle')->color('danger')
                ->visible(fn () => $can() && $sub() && $sub()->status !== SubscriptionStatus::Suspended)
                ->schema([Textarea::make('reason')->required()->maxLength(255)])
                ->requiresConfirmation()
                ->action(fn (array $data) => $this->attempt('Subscription suspended', fn (SubscriptionService $s) => $s->suspend($sub(), $data['reason']))),

            Action::make('reactivateSubscription')->label('Reactivate subscription')->icon('heroicon-o-play-circle')->color('success')
                ->visible(fn () => $can() && $sub()?->status === SubscriptionStatus::Suspended)
                ->requiresConfirmation()
                ->action(fn () => $this->attempt('Subscription reactivated', fn (SubscriptionService $s) => $s->reactivate($sub()))),

            Action::make('cancelSubscription')->label('Cancel subscription')->icon('heroicon-o-x-circle')->color('danger')
                ->visible(fn () => $can() && $sub() && $sub()->status !== SubscriptionStatus::Cancelled)
                ->schema([Textarea::make('reason')->maxLength(255)])
                ->requiresConfirmation()
                ->modalDescription(__('The tenant loses access immediately. Data is preserved.'))
                ->action(fn (array $data) => $this->attempt('Subscription cancelled', fn (SubscriptionService $s) => $s->cancel($sub(), $data['reason'] ?? null))),
        ];
    }

    private function accountActions(): array
    {
        $can = fn () => Gate::allows('suspend', $this->record);

        return [
            Action::make('suspendTenant')->label('Suspend account')->icon('heroicon-o-no-symbol')->color('danger')
                ->visible(fn () => $can() && $this->record->status === TenantStatus::Active)
                ->schema([Textarea::make('reason')->required()->maxLength(255)])
                ->requiresConfirmation()
                ->action(fn (array $data) => $this->attempt('Account suspended', fn (TenantAdministration $t) => $t->suspend($this->record, $data['reason']))),

            Action::make('deactivateTenant')->label('Deactivate account')->icon('heroicon-o-archive-box')->color('gray')
                ->visible(fn () => $can() && $this->record->status === TenantStatus::Active)
                ->schema([Textarea::make('reason')->required()->maxLength(255)])
                ->requiresConfirmation()
                ->action(fn (array $data) => $this->attempt('Account deactivated', fn (TenantAdministration $t) => $t->deactivate($this->record, $data['reason']))),

            Action::make('reactivateTenant')->label('Reactivate account')->icon('heroicon-o-check-circle')->color('success')
                ->visible(fn () => $can() && $this->record->status !== TenantStatus::Active)
                ->requiresConfirmation()
                ->action(fn () => $this->attempt('Account reactivated', fn (TenantAdministration $t) => $t->reactivate($this->record))),
        ];
    }

    private function attempt(string $success, Closure $callback): void
    {
        try {
            app()->call($callback);
            Notification::make()->title($success)->success()->send();
        } catch (DomainException $e) {
            Notification::make()->title(__('Action not allowed'))->body(__($e->getMessage()))->danger()->send();
        }

        $this->record->refresh();
        $this->record->unsetRelation('currentSubscription');
    }

    /** @param class-string<\BackedEnum> $enum */
    private static function enumOptions(string $enum): array
    {
        return collect($enum::cases())->mapWithKeys(fn ($c) => [$c->value => $c->label()])->all();
    }
}
