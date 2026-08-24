<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ChatIdentity;
use App\Models\FcmToken;
use App\Models\Message;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Pool;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * FCM push notifications via the HTTP v1 API (the legacy server key API
 * is deprecated by Google).
 *
 * Sends are SYNCHRONOUS per project constraints: we persist + broadcast the
 * message first, then push. Failures are logged, never thrown — a broken
 * push must not fail the send request.
 *
 * Credentials: path to a Firebase service-account JSON in FCM_CREDENTIALS_PATH.
 * If unset, every send is skipped with a warning (graceful degradation).
 */
final class FcmService
{
    private const OAUTH_TOKEN_URL = 'https://oauth2.googleapis.com/token';

    private ?string $cachedAccessToken = null;

    private ?int $cachedAccessTokenExpiry = null;

    /**
     * Send a push notification for a new message to all of the receiver's
     * registered devices (web + mobile). Failures are logged, not thrown.
     */
    public function sendNewMessage(ChatIdentity $receiver, Message $message): void
    {
        $tokens = FcmToken::query()
            ->where('identity_id', $receiver->id)
            ->pluck('token')
            ->all();

        if ($tokens === []) {
            return; // No device registered yet — nothing to push.
        }

        $senderName = $message->sender?->displayName() ?? 'New message';
        $body = $message->body
            ?? optional($message->attachments)->map(fn ($a): string => '📎 ' . $a->original_name)->implode("\n")
            ?? 'Sent a file';

        $notification = [
            'title' => $senderName,
            'body' => mb_substr((string) $body, 0, 200),
        ];

        $data = [
            'conversation_id' => (string) $message->conversation_id,
            'message_id' => (string) $message->id,
            'type' => $message->type,
        ];

        try {
            $accessToken = $this->accessToken();
            if ($accessToken === null) {
                return;
            }

            // All device sends fire in parallel — one slow device should not
            // hold up the rest (no queues, so this is the closest we get).
            Http::pool(fn (Pool $pool): array => array_map(
                fn (string $token): PendingRequest => $pool->withToken($accessToken)
                    ->acceptJson()
                    ->timeout(10)
                    ->post($this->sendUrl(), [
                        'message' => [
                            'token' => $token,
                            'notification' => $notification,
                            'data' => $data,
                        ],
                    ]),
                $tokens,
            ));
        } catch (Throwable $e) {
            Log::error('FCM send failed.', [
                'receiver_identity_id' => $receiver->id,
                'message_id' => $message->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Upsert a device token for an identity.
     */
    public function registerToken(ChatIdentity $identity, string $token, string $deviceType): FcmToken
    {
        if (! in_array($deviceType, [FcmToken::DEVICE_WEB, FcmToken::DEVICE_ANDROID, FcmToken::DEVICE_IOS], true)) {
            throw new InvalidArgumentException('Unknown device type: ' . $deviceType);
        }

        /** @var FcmToken $fcmToken */
        $fcmToken = FcmToken::query()->updateOrCreate(
            ['identity_id' => $identity->id, 'token' => $token],
            ['device_type' => $deviceType],
        );

        return $fcmToken;
    }

    public function revokeToken(ChatIdentity $identity, string $token): void
    {
        FcmToken::query()
            ->where('identity_id', $identity->id)
            ->where('token', $token)
            ->delete();
    }

    /**
     * OAuth2 access token for the Firebase service account, cached in-memory
     * for the lifetime of the request / php-fpm worker up to expiry.
     */
    private function accessToken(): ?string
    {
        $now = time();

        if (
            $this->cachedAccessToken !== null
            && $this->cachedAccessTokenExpiry !== null
            && $now < $this->cachedAccessTokenExpiry - 60
        ) {
            return $this->cachedAccessToken;
        }

        $credentials = $this->serviceAccount();
        if ($credentials === null) {
            return null;
        }

        $assertion = $this->buildJwtAssertion($credentials);

        try {
            $response = Http::asForm()->post(self::OAUTH_TOKEN_URL, [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $assertion,
            ]);
        } catch (Throwable $e) {
            Log::error('FCM OAuth token exchange failed.', ['error' => $e->getMessage()]);

            return null;
        }

        if ($response->failed()) {
            Log::error('FCM OAuth token exchange failed.', [
                'status' => $response->status(),
                'body' => $response->body(),
            ]);

            return null;
        }

        $data = $response->json();

        $this->cachedAccessToken = $data['access_token'] ?? null;
        $this->cachedAccessTokenExpiry = $now + (int) ($data['expires_in'] ?? 3600);

        return $this->cachedAccessToken;
    }

    /**
     * Load + validate the Firebase service-account JSON.
     *
     * @return array<string, string>|null
     */
    private function serviceAccount(): ?array
    {
        $path = config('services.fcm.credentials_path');

        if ($path === null || $path === '' || ! is_file($path)) {
            Log::warning('FCM credentials missing — set FCM_CREDENTIALS_PATH to the service-account JSON.');

            return null;
        }

        try {
            $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable $e) {
            Log::error('FCM credentials file unreadable.', ['error' => $e->getMessage()]);

            return null;
        }

        if (! is_array($decoded)) {
            Log::error('FCM credentials file is not a JSON object.');

            return null;
        }

        /** @var array<string, string> $decoded */
        return $decoded;
    }

    /**
     * Build the self-signed RS256 JWT assertion for the token endpoint.
     * (Uses OpenSSL directly — no extra package needed.)
     *
     * @param array<string, string> $credentials
     */
    private function buildJwtAssertion(array $credentials): string
    {
        $now = time();
        $header = $this->base64UrlEncode(json_encode(['alg' => 'RS256', 'typ' => 'JWT'], JSON_THROW_ON_ERROR));

        $claims = $this->base64UrlEncode(json_encode([
            'iss' => $credentials['client_email'] ?? '',
            'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
            'aud' => self::OAUTH_TOKEN_URL,
            'iat' => $now,
            'exp' => $now + 3600,
        ], JSON_THROW_ON_ERROR));

        $signingInput = $header . '.' . $claims;
        $privateKey = openssl_pkey_get_private((string) ($credentials['private_key'] ?? ''));

        if ($privateKey === false) {
            throw new RuntimeException('Invalid private key in FCM credentials.');
        }

        openssl_sign($signingInput, $signature, $privateKey, OPENSSL_ALGO_SHA256);

        return $signingInput . '.' . $this->base64UrlEncode($signature);
    }

    private function sendUrl(): string
    {
        $projectId = (string) (config('services.fcm.project_id') ?: $this->projectFromCredentials());

        return 'https://fcm.googleapis.com/v1/projects/' . $projectId . '/messages:send';
    }

    private function projectFromCredentials(): string
    {
        $credentials = $this->serviceAccount();

        return (string) ($credentials['project_id'] ?? '');
    }

    private function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}