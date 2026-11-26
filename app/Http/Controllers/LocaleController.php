<?php

namespace App\Http\Controllers;

use App\Http\Middleware\SetLocale;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Saves the signed-in user's interface language (English / Arabic). */
class LocaleController
{
    public function __invoke(Request $request, string $locale): RedirectResponse
    {
        abort_unless(isset(SetLocale::SUPPORTED[$locale]), 404);
        $request->user()->forceFill(['locale' => $locale])->save();

        return redirect()->back(fallback: '/');
    }
}
