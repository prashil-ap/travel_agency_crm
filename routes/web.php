<?php

use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

// Private tenant documents: signed + authenticated + membership + record policy (see controller).
Route::get('/documents/{attachment}', \App\Domain\Shared\Attachments\AttachmentDownloadController::class)
    ->whereNumber('attachment')
    ->middleware('signed')
    ->name('attachments.download');

// Interface language for the signed-in user (English / Arabic).
Route::get('/locale/{locale}', \App\Http\Controllers\LocaleController::class)
    ->whereIn('locale', ['en', 'ar'])
    ->middleware(['auth', 'throttle:20,1'])
    ->name('locale.switch');
