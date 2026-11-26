<?php

namespace App\Filament\App\Pages;

use App\Domain\Dashboard\AgencyDashboard;
use Filament\Pages\Dashboard as BaseDashboard;
use Filament\Support\Icons\Heroicon;

/** Custom, role-aware agency dashboard (replaces Filament's widget dashboard). */
class Dashboard extends BaseDashboard
{
    use \App\Filament\Shared\TranslatesPageLabels;

    protected string $view = 'filament.app.pages.dashboard';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedSquares2x2;

    protected static ?int $navigationSort = -100;

    public function getWidgets(): array
    {
        return [];
    }

    public function getTitle(): string
    {
        return __('Dashboard');
    }

    public function getHeading(): string
    {
        return '';
    }

    public function data(): array
    {
        return app(AgencyDashboard::class)->for(auth()->user());
    }

    public function greeting(): string
    {
        $tz = app(\App\Domain\Tenancy\TenantContext::class)->get()?->timezone ?? config('app.timezone');
        $h = (int) now($tz)->format('G');

        return match (true) {
            $h < 12 => __('Good morning'),
            $h < 17 => __('Good afternoon'),
            default => __('Good evening'),
        };
    }
}
