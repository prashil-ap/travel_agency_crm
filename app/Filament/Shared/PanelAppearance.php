<?php

namespace App\Filament\Shared;

use Filament\Panel;
use Filament\Support\Colors\Color;
use Filament\Support\Enums\Width;
use Filament\View\PanelsRenderHook;

/**
 * Central look & feel for both panels: light-only, design-system palette, typography, brand,
 * sidebar behaviour and the branded sign-in screen. Styling itself lives in
 * resources/css/filament/design-system.css.
 */
final class PanelAppearance
{
    /**
     * Hand-tuned scales (OKLCH). Filament's automatic generator over-saturates dark colours, so the
     * navy and teal are defined explicitly: primary-600 ≈ #243B53 (buttons, links), info-600 ≈ #168C83.
     */
    public const NAVY = [
        50 => 'oklch(0.97 0.005 250)', 100 => 'oklch(0.935 0.011 250)', 200 => 'oklch(0.86 0.022 250)',
        300 => 'oklch(0.74 0.035 250)', 400 => 'oklch(0.60 0.045 250)', 500 => 'oklch(0.46 0.05 250)',
        600 => 'oklch(0.35 0.05 252)', 700 => 'oklch(0.30 0.048 252)', 800 => 'oklch(0.26 0.045 255)',
        900 => 'oklch(0.21 0.038 257)', 950 => 'oklch(0.16 0.03 260)',
    ];

    public const TEAL = [
        50 => 'oklch(0.97 0.02 185)', 100 => 'oklch(0.94 0.04 185)', 200 => 'oklch(0.88 0.07 185)',
        300 => 'oklch(0.80 0.10 185)', 400 => 'oklch(0.70 0.11 185)', 500 => 'oklch(0.62 0.105 185)',
        600 => 'oklch(0.56 0.095 185)', 700 => 'oklch(0.48 0.08 185)', 800 => 'oklch(0.40 0.065 185)',
        900 => 'oklch(0.34 0.05 185)', 950 => 'oklch(0.25 0.04 185)',
    ];

    public static function colors(): array
    {
        return [
            'primary' => self::NAVY,
            'info' => self::TEAL,
            'gray' => Color::Slate,
            'success' => Color::Emerald,
            'warning' => Color::Amber,
            'danger' => Color::Red,
        ];
    }

    public static function apply(Panel $panel, string $variant): Panel
    {
        return $panel
            ->darkMode(false) // light mode only; never follows the OS dark preference
            ->colors(self::colors())
            ->font('Inter')
            ->brandName($variant === 'platform' ? 'Travel SaaS · Platform' : 'Travel Agency Suite')
            ->brandLogo(fn () => view('filament.shared.brand', ['variant' => $variant]))
            ->brandLogoHeight('1.75rem')
            ->favicon(asset('favicon.ico'))
            ->sidebarCollapsibleOnDesktop()
            ->sidebarWidth('16rem')
            ->collapsedSidebarWidth('4.25rem')
            ->maxContentWidth(Width::Full)
            ->globalSearchKeyBindings(['mod+k'])
            ->renderHook(
                PanelsRenderHook::SIMPLE_LAYOUT_START,
                fn () => auth()->check() ? '' : view('filament.shared.auth-aside', ['variant' => $variant])->render(),
            )
            // Arabic / English: per-user language; Arabic renders right-to-left. SetLocale is
            // registered by each panel provider (agency panel: tenant group, so the organisation's
            // default language is known; platform panel: auth group). Laravel keeps only the first
            // copy of a duplicated middleware, so it must be listed exactly once per panel.
            ->userMenuItems([
                \Filament\Actions\Action::make('language')
                    ->label(fn () => app()->getLocale() === 'ar' ? 'English' : 'العربية')
                    ->icon('heroicon-o-language')
                    ->url(fn () => route('locale.switch', app()->getLocale() === 'ar' ? 'en' : 'ar')),
            ]);
    }
}
