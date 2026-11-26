<?php

namespace App\Http\Middleware;

use Carbon\Carbon;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Chooses the interface language: the user's own choice, else the organisation's default, else
 * the app default. Arabic switches Filament to RTL automatically (its layout direction string).
 * Registered as persistent panel middleware so Livewire updates render in the same language.
 */
class SetLocale
{
    public const SUPPORTED = ['en' => 'English', 'ar' => 'العربية'];

    public function handle(Request $request, Closure $next): Response
    {
        // Read without triggering strict-mode MissingAttributeException on partially loaded models.
        $user = $request->user();
        $userLocale = $user ? ($user->getAttributes()['locale'] ?? null) : null;
        $tenant = Filament::getTenant(); // known in the tenant middleware run; null in the auth run
        $tenantLocale = $tenant ? ($tenant->getAttributes()['default_locale'] ?? null) : null;

        $locale = $userLocale ?: $tenantLocale ?: config('app.locale');
        if (isset(self::SUPPORTED[$locale])) {
            app()->setLocale($locale);
            Carbon::setLocale($locale);
        }

        return $next($request);
    }
}
