<?php

namespace App\Filament\Platform\Resources\Tenants\Schemas;

use App\Domain\Modules\ModuleAccess;
use App\Domain\Platform\Enums\SubscriptionStatus;
use App\Domain\Platform\Services\UsageLimiter;
use App\Domain\Tenancy\Models\Tenant;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class TenantInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->columns(3)->components([
            Section::make('Organisation')->columnSpan(1)->schema([
                TextEntry::make('name'),
                TextEntry::make('slug'),
                TextEntry::make('legal_name')->placeholder('-'),
                TextEntry::make('status')->badge()->formatStateUsing(fn ($state) => ucfirst($state->value)),
                TextEntry::make('suspended_at')->dateTime()->placeholder('-'),
                TextEntry::make('timezone'),
                TextEntry::make('base_currency'),
            ]),
            Section::make('Current subscription')->columnSpan(1)->schema([
                TextEntry::make('currentSubscription.plan.name')->label('Plan')->placeholder(__('None')),
                TextEntry::make('currentSubscription.status')->label('Status')->badge()
                    ->formatStateUsing(fn (?SubscriptionStatus $state) => $state?->label())
                    ->color(fn (?SubscriptionStatus $state) => $state?->color() ?? 'gray'),
                TextEntry::make('currentSubscription.billing_interval')->label('Billing')->formatStateUsing(fn ($state) => $state?->label()),
                TextEntry::make('currentSubscription.price')->label('Price')
                    ->formatStateUsing(fn ($state, Tenant $record) => $record->currentSubscription?->currency.' '.$state),
                TextEntry::make('currentSubscription.starts_at')->label('Started')->date(),
                TextEntry::make('currentSubscription.ends_at')->label('Ends')->date(),
                TextEntry::make('currentSubscription.grace_ends_at')->label('Grace until')->date()->placeholder('-'),
                TextEntry::make('currentSubscription.suspension_reason')->label('Suspension reason')->placeholder('-'),
            ]),
            Section::make('Usage')->columnSpan(1)->schema([
                TextEntry::make('usage_users')->label('Active users')
                    ->state(fn (Tenant $record) => self::fmt(app(UsageLimiter::class)->usage($record)['users'])),
                TextEntry::make('usage_branches')->label('Branches')
                    ->state(fn (Tenant $record) => self::fmt(app(UsageLimiter::class)->usage($record)['branches'])),
                TextEntry::make('usage_storage')->label('Storage (MB)')
                    ->state(fn (Tenant $record) => self::fmt(app(UsageLimiter::class)->usage($record)['storage_mb'])),
            ]),
            // Shows entitlement status only; no tenant business data.
            Section::make('Modules')->columnSpanFull()->columns(3)->schema([
                TextEntry::make('modules_enabled')->label('Enabled')->badge()->color('success')
                    ->state(fn (Tenant $record) => self::modules($record, fn ($r) => $r['enabled'])),
                TextEntry::make('modules_off')->label('In plan, switched off by organisation')->badge()->color('gray')
                    ->state(fn (Tenant $record) => self::modules($record, fn ($r) => $r['entitled'] && ! $r['enabled']))
                    ->placeholder(__('None')),
                TextEntry::make('modules_not_entitled')->label('Not in plan')->badge()->color('danger')
                    ->state(fn (Tenant $record) => self::modules($record, fn ($r) => ! $r['entitled']))
                    ->placeholder(__('None')),
            ]),
        ]);
    }

    /** @return list<string> */
    private static function modules(Tenant $tenant, callable $filter): array
    {
        return collect(app(ModuleAccess::class)->overview($tenant))
            ->filter($filter)->map(fn ($r) => $r['module']->label())->values()->all();
    }

    private static function fmt(array $u): string
    {
        return $u['used'].' / '.($u['limit'] ?? 'Unlimited');
    }
}
