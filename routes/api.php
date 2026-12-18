<?php

use App\Http\Controllers\Bitrix\EventController;
use App\Http\Controllers\Bitrix\InstallController;
use App\Http\Controllers\Bitrix\SettingsController;
use App\Http\Controllers\Instagram\AttachmentController;
use App\Http\Controllers\Instagram\OAuthController;
use App\Http\Controllers\Instagram\WebhookController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Stateless routes
|--------------------------------------------------------------------------
|
| Every endpoint is called either by Bitrix24, by Meta or from a page inside the
| Bitrix24 iframe, where sessions and CSRF cookies do not work. Each one
| authenticates the caller itself: application token, OAuth exchange, request
| signature, the encrypted settings token or a signed link.
|
*/

Route::get('/', fn () => response()->json(['name' => config('app.name'), 'status' => 'ok']));

Route::prefix('bitrix')->name('bitrix.')->group(function () {
    Route::post('install', InstallController::class)->name('install');
    Route::match(['get', 'post'], 'app', fn () => response()->view('bitrix.app'))->name('app');
    Route::post('events', EventController::class)->name('events');

    Route::match(['get', 'post'], 'settings', [SettingsController::class, 'show'])->name('settings.show');
    Route::post('settings/echo-user', [SettingsController::class, 'updateEchoUser'])->name('settings.echo-user');
    Route::post('settings/disconnect', [SettingsController::class, 'disconnect'])->name('settings.disconnect');
});

Route::prefix('instagram')->name('instagram.')->group(function () {
    Route::get('oauth/start', [OAuthController::class, 'start'])->name('oauth.start');
    Route::get('oauth/callback', [OAuthController::class, 'callback'])->name('oauth.callback');

    Route::get('webhook', [WebhookController::class, 'verify'])->name('webhook.verify');
    Route::post('webhook', [WebhookController::class, 'receive'])->name('webhook.receive');

    // The file name at the end is for the downloader, which may judge a file by its address.
    Route::get('attachments/{message}/{index}/{name}', [AttachmentController::class, 'show'])
        ->whereNumber('index')
        ->middleware('signed:relative')
        ->name('attachments.show');
});
