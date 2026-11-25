<?php

namespace App\Domain\Modules\Http\Middleware;

use App\Domain\Modules\Module;
use App\Domain\Modules\ModuleAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route middleware for custom (non-Filament) tenant routes and exports: ->middleware('module:hotels').
 * Must run after the tenant context is set. Multiple modules = all required.
 */
class EnsureModuleEnabled
{
    public function __construct(private ModuleAccess $modules) {}

    public function handle(Request $request, Closure $next, string ...$modules): Response
    {
        foreach ($modules as $key) {
            abort_unless($this->modules->enabled(Module::from($key)), 403, 'This module is not enabled for your organisation.');
        }

        return $next($request);
    }
}
