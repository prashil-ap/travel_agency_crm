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
