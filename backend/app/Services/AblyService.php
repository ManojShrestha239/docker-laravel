<?php

declare(strict_types=1);

namespace App\Services;

use Ably\AblyRest;
use App\Models\ChatIdentity;
use App\Models\Conversation;
use App\Models\Message;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Thin wrapper around the Ably REST SDK.
 *
 * - Generates short-lived, capability-scoped token requests for clients
 *   (never exposes the API key).
 * - Publishes chat events (message.new, message.status, typing, presence).
 *
 * Channel scheme (kept simple — one channel per conversation, plus typing
 * and per-user presence channels):
 *   conversation-{id}        → messages + read receipts
 *   typing-{id}              → ephemeral typing indicators
 *   presence-user-{identity} → online/offline/last-seen per identity
 */
final class AblyService
{
    private ?AblyRest $client = null;

    public function channelFor(Conversation $conversation): string
    {
        return 'conversation-' . $conversation->id;
    }

    public function typingChannelFor(Conversation $conversation): string
    {
        return 'typing-' . $conversation->id;
    }

    public function presenceChannelFor(ChatIdentity $identity): string
    {
        return 'presence-user-' . $identity->id;
    }

    private function client(): AblyRest
    {
        if ($this->client === null) {
            $this->client = new AblyRest(config('services.ably.key'));
        }

        return $this->client;
    }

    /**
     * Build the channel capability map for one identity.
     *
     * The identity may only publish/subscribe/history on channels of
     * conversations they actively participate in — plus their own
     * presence channel. Everything else is denied at the token level.
     *
     * @return array<string, array<int, string>>
     */
    public function capabilitiesFor(ChatIdentity $identity): array
    {
        $conversationCaps = ['publish', 'subscribe', 'history'];
        $presenceCaps = ['presence'];

        $capabilities = [
            $this->presenceChannelFor($identity) => $presenceCaps,
        ];

        foreach ($identity->conversations()->wherePivotNull('left_at')->get() as $conversation) {
            /** @var Conversation $conversation */
            $capabilities[$this->channelFor($conversation)] = $conversationCaps;
            $capabilities[$this->typingChannelFor($conversation)] = $conversationCaps;

            // The client subscribes to each participant's presence channel to
            // show online/last-seen — grant the presence capability for the
            // other members of this conversation.
            foreach ($conversation->activeParticipants as $participant) {
                /** @var \App\Models\ConversationParticipant $participant */
                $capabilities[$this->presenceChannelFor($participant->identity)] = $presenceCaps;
            }
        }

        return $capabilities;
    }

    /**
     * A signed token request the client exchanges for Ably credentials.
     *
     * @return array<string, mixed>
     */
    public function tokenRequestFor(ChatIdentity $identity): array
    {
        // NOTE: pass the params as a plain array — AblyRest::createTokenRequest
        // in ably-php 1.1 throws when handed a TokenRequest object
        // (array_key_exists on the object). Array form is stable.
        $signed = $this->client()->auth->createTokenRequest([
            'ttl' => 60 * 60 * 2, // 2 hours
            'clientId' => 'identity-' . $identity->id,
            'capability' => $this->capabilitiesFor($identity),
        ]);

        // Normalize the SDK's TokenRequest object to a plain array the
        // client (Ably JS `auth.authorize`) accepts.
        return [
            'keyName' => $signed->keyName,
            'ttl' => $signed->ttl,
            'capability' => $signed->capability,
            'clientId' => $signed->clientId,
            'timestamp' => $signed->timestamp,
            'nonce' => $signed->nonce,
            'mac' => $signed->mac,
        ];
    }

    /**
     * Recent history for a conversation channel (server-side verification,
     * and can power offline/reconnect catch-up).
     *
     * @return array<int, mixed>
     */
    public function history(Conversation $conversation, int $limit = 50): array
    {
        if (empty(config('services.ably.key'))) {
            return [];
        }

        try {
            $result = $this->client()->channels->get($this->channelFor($conversation))
                ->history(['limit' => $limit]);

            return $result['items'] ?? [];
        } catch (Throwable $e) {
            Log::error('Ably history failed.', [
                'channel' => $this->channelFor($conversation),
                'error' => $e->getMessage(),
            ]);

            return [];
        }
    }

    /**
     * Publish a new message to its conversation channel.
     *
     * @return array<string, mixed>
     */
    public function publishNewMessage(Message $message): array
    {
        return $this->publish(
            $this->channelFor($message->conversation),
            'message.new',
            [
                'id' => $message->id,
                'conversation_id' => $message->conversation_id,
                'sender_identity_id' => $message->sender_identity_id,
                'receiver_identity_id' => $message->receiver_identity_id,
                'body' => $message->body,
                'type' => $message->type,
                'status' => $message->status,
                'created_at' => $message->created_at?->toIso8601String(),
                'attachments' => $message->attachments
                    ->map(static fn ($a): array => [
                        'id' => $a->id,
                        'original_name' => $a->original_name,
                        'mime_type' => $a->mime_type,
                        'size' => $a->size,
                        'url' => $a->url(),
                    ]),
            ],
        );
    }

    /**
     * Broadcast a status change (delivered/read) for a message.
     *
     * @return array<string, mixed>
     */
    public function publishStatusUpdate(Message $message): array
    {
        return $this->publish(
            $this->channelFor($message->conversation),
            'message.status',
            [
                'message_id' => $message->id,
                'status' => $message->status,
            ],
        );
    }

    /**
     * Ephemeral typing indicator — never persisted.
     *
     * @return array<string, mixed>
     */
    public function publishTyping(ChatIdentity $identity, Conversation $conversation, bool $isTyping): array
    {
        return $this->publish(
            $this->typingChannelFor($conversation),
            'typing',
            [
                'identity_id' => $identity->id,
                'is_typing' => $isTyping,
            ],
        );
    }

    /**
     * Broadcast presence (online/offline/last seen) to subscribers of a user.
     *
     * @return array<string, mixed>
     */
    public function publishPresence(ChatIdentity $identity, bool $isOnline, ?string $lastSeenAt): array
    {
        return $this->publish(
            $this->presenceChannelFor($identity),
            'presence.change',
            [
                'identity_id' => $identity->id,
                'is_online' => $isOnline,
                'last_seen_at' => $lastSeenAt,
            ],
        );
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function publish(string $channel, string $event, array $payload): array
    {
        if (empty(config('services.ably.key'))) {
            Log::warning('Ably publish skipped — no ABLY_KEY configured.', [
                'channel' => $channel,
                'event' => $event,
            ]);

            return ['skipped' => true];
        }

        try {
            // NOTE: the SDK's Channel::publish() returns `true` on success
            // (and throws on failure) — it never returns an array. Normalize
            // to a result array so callers get a consistent shape.
            $this->client()->channels->get($channel)->publish($event, $payload);

            return ['published' => true];
        } catch (Throwable $e) {
            // Real-time publish must NEVER break the request (message is
            // already persisted). Log and move on.
            Log::error('Ably publish failed.', [
                'channel' => $channel,
                'event' => $event,
                'error' => $e->getMessage(),
            ]);

            return ['error' => $e->getMessage()];
        }
    }
}