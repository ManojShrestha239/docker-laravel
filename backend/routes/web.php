<?php

declare(strict_types=1);

use App\Http\Controllers\ChatController;
use App\Http\Controllers\DashboardAuthController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;

/*
|--------------------------------------------------------------------------
| Dashboard routes — session auth (users table)
|--------------------------------------------------------------------------
|
| The chat SPA and its JSON endpoints all sit behind `auth`. The mobile app
| uses the same controllers through routes/api.php with a JWT — the service
| layer is shared, so behavior stays identical.
|
*/

Route::get('/login', [DashboardAuthController::class, 'loginPage'])->name('login');
Route::post('/login', [DashboardAuthController::class, 'login'])->name('login.submit');

// FCM web-push service worker — Blade-rendered so the sender id comes
// from config, never a hardcoded static file. Public (service workers
// cannot be authenticated).
Route::get('/firebase-messaging-sw.js', function () {
    return response(View::make('firebase-messaging-sw'))
        ->header('Content-Type', 'application/javascript')
        ->header('Service-Worker-Allowed', '/');
})->name('firebase.sw');

Route::middleware('auth')->group(function (): void {
    Route::get('/', [DashboardAuthController::class, 'index'])->name('chat');
    Route::post('/logout', [DashboardAuthController::class, 'logout'])->name('logout');

    // Chat JSON API (same controllers as the mobile API).
    Route::get('/identities/search', [ChatController::class, 'searchIdentities']);
    Route::get('/conversations', [ChatController::class, 'conversations']);
    Route::post('/conversations', [ChatController::class, 'storeConversation']);

    Route::get('/conversations/{conversation}/messages', [ChatController::class, 'messages']);
    Route::post('/conversations/{conversation}/messages', [ChatController::class, 'sendMessage']);
    Route::post('/conversations/{conversation}/read', [ChatController::class, 'markConversationRead']);
    Route::post('/conversations/{conversation}/typing', [ChatController::class, 'typing']);

    Route::get('/ably-token', [ChatController::class, 'ablyToken']);
    Route::get('/presence/{identity}', [ChatController::class, 'showPresence']);
    Route::post('/presence', [ChatController::class, 'presence']);
    Route::post('/messages/{message}/delivered', [ChatController::class, 'markMessageDelivered']);
    Route::post('/fcm-token', [DashboardAuthController::class, 'registerFcmToken']);
});