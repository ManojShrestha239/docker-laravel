<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Ably real-time
    |--------------------------------------------------------------------------
    | Key comes from .env — NEVER hardcode it.
    | See AGENTS.md for the capability list the key must have enabled.
    */
    'ably' => [
        'key' => env('ABLY_KEY'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Firebase Cloud Messaging (HTTP v1)
    |--------------------------------------------------------------------------
    | credentials_path points at a Firebase service-account JSON. When absent,
    | FcmService logs a warning and skips sends (graceful degradation).
    */
    'fcm' => [
        'credentials_path' => env('FCM_CREDENTIALS_PATH'),
        'project_id' => env('FCM_PROJECT_ID'),
        'sender_id' => env('FCM_SENDER_ID'),
        // The project's Firebase API key (AIza...). Used by the browser
        // (page + service worker) to initialize the web SDK — it is NOT
        // secret on the client; FCM sending uses the service account only.
        'api_key' => env('FCM_SERVER_KEY'),
        // Web app ID (1:<project>:web:<...>) from Firebase console. Required
        // by the browser SDK's Installations (FCM getToken). Missing → push
        // is skipped client-side; chat still works.
        'app_id' => env('FCM_APP_ID'),
        // Web Push VAPID key (public key pair from Firebase console > Project
        // settings > Cloud Messaging > Web configuration). Required by modern
        // FCM web apps for getToken() / push registration.
        'vapid_key' => env('FCM_VAPID_KEY'),
    ],

];