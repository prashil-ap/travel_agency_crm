<?php

namespace App\Providers\Filament;

use App\Domain\Platform\Enums\SubscriptionStatus;
use App\Domain\Platform\Http\Middleware\EnsureTenantSubscriptionActive;
use App\Domain\Tenancy\Http\Middleware\SetTenantContext;
use App\Domain\Tenancy\Models\Tenant;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Pages\Dashboard;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Widgets\AccountWidget;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AppPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->brandName('Travel Agency')
            ->id('app')
            ->path('app')
            ->login()
            ->tenant(Tenant::class, slugAttribute: 'slug')
            ->tenantMiddleware([
                SetTenantContext::class,
                EnsureTenantSubscriptionActive::class,
            ], isPersistent: true)
            ->renderHook(PanelsRenderHook::CONTENT_START, function (): string {
                $sub = view()->shared('tenantSubscription');

                return $sub?->status === SubscriptionStatus::Grace
                    ? view('platform.grace-banner', ['subscription' => $sub])->render()
                    : '';
            })
            ->colors([
                'primary' => Color::Sky,
            ])
            ->discoverResources(in: app_path('Filament/App/Resources'), for: 'App\Filament\App\Resources')
            ->discoverPages(in: app_path('Filament/App/Pages'), for: 'App\Filament\App\Pages')
            ->pages([
                Dashboard::class,
            ])
            ->discoverWidgets(in: app_path('Filament/App/Widgets'), for: 'App\Filament\App\Widgets')
            ->widgets([
                AccountWidget::class,
            ])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ]);
    }
}
