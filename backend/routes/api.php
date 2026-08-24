<?php

declare(strict_types=1);

use App\Http\Controllers\ChatController;
use App\Http\Controllers\MobileAuthController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes — Mobile clients (tymon/jwt-auth)
|--------------------------------------------------------------------------
|
| Auth: `Authorization: Bearer <jwt>` issued against the `mobileusers`
| provider (api guard). Everything after /register and /login requires
| a valid token.
|
*/

Route::get('/health', static fn (): array => ['status' => 'ok']);

Route::post('/register', [MobileAuthController::class, 'register']);
Route::post('/login', [MobileAuthController::class, 'login']);

Route::middleware('auth:api')->group(function (): void {
    Route::post('/logout', [MobileAuthController::class, 'logout']);

    // People discovery + conversations.
    Route::get('/identities/search', [ChatController::class, 'searchIdentities']);
    Route::get('/conversations', [ChatController::class, 'conversations']);
    Route::post('/conversations', [ChatController::class, 'storeConversation']);

    // Conversation-scoped.
    Route::get('/conversations/{conversation}/messages', [ChatController::class, 'messages']);
    Route::post('/conversations/{conversation}/messages', [ChatController::class, 'sendMessage']);
    Route::post('/conversations/{conversation}/read', [ChatController::class, 'markConversationRead']);
    Route::post('/conversations/{conversation}/typing', [ChatController::class, 'typing']);

    // Identity-level.
    Route::get('/ably-token', [ChatController::class, 'ablyToken']);
    Route::get('/presence/{identity}', [ChatController::class, 'showPresence']);
    Route::post('/presence', [ChatController::class, 'presence']);
    Route::post('/messages/{message}/delivered', [ChatController::class, 'markMessageDelivered']);
    Route::post('/fcm-token', [ChatController::class, 'registerFcmToken']);
    Route::delete('/fcm-token', [ChatController::class, 'revokeFcmToken']);
});