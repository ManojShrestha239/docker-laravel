<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\CurrentIdentity;
use App\Http\Requests\StoreConversationRequest;
use App\Http\Requests\StoreFcmTokenRequest;
use App\Http\Requests\StoreMessageRequest;
use App\Http\Requests\TypingRequest;
use App\Http\Resources\ChatIdentityResource;
use App\Http\Resources\ConversationResource;
use App\Http\Resources\MessageResource;
use App\Models\ChatIdentity;
use App\Models\Conversation;
use App\Models\Message;
use App\Services\AblyService;
use App\Services\ChatService;
use App\Services\FcmService;
use App\Services\MessageService;
use App\Services\PresenceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class ChatController extends Controller
{
    use CurrentIdentity;

    public function __construct(
        private readonly ChatService $chat,
        private readonly MessageService $messages,
        private readonly AblyService $ably,
        private readonly FcmService $fcm,
        private readonly PresenceService $presence,
    ) {
    }

    /**
     * List conversations for the current user (peer names, unread counts,
     * last message). Works for both dashboard (session) and mobile (JWT).
     */
    public function conversations(): AnonymousResourceCollection
    {
        $identity = $this->currentIdentityOrFail();

        return ConversationResource::collection($this->chat->listForIdentity($identity));
    }

    /**
     * Search dashboard + mobile users by name/email/phone for the
     * "start a chat" pickers.
     */
    public function searchIdentities(Request $request): AnonymousResourceCollection
    {
        $identity = $this->currentIdentityOrFail();

        return ChatIdentityResource::collection(
            $this->chat->searchIdentities(
                (string) $request->string('q', ''),
                $identity->id,
                (int) $request->integer('limit', 20),
            ),
        );
    }

    /**
     * Create a direct conversation with a peer, or a new group.
     */
    public function storeConversation(StoreConversationRequest $request): JsonResponse
    {
        $identity = $this->currentIdentityOrFail();
        $data = $request->validated();

        if ($data['type'] === Conversation::TYPE_DIRECT) {
            $peer = ChatIdentity::query()->findOrFail((int) $data['participant_identity_id']);

            if ($peer->id === $identity->id) {
                abort(422, 'You cannot start a chat with yourself.');
            }

            $conversation = $this->chat->findOrCreateDirect($identity, $peer);
        } else {
            $conversation = $this->chat->createGroup($identity, (string) $data['name'], $data['participant_identity_ids'] ?? []);
        }

        return (new ConversationResource($conversation->load(['participants.identity'])))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * Send a text and/or file message.
     */
    public function sendMessage(StoreMessageRequest $request, Conversation $conversation): JsonResponse
    {
        $identity = $this->currentIdentityOrFail();
        $this->ensureParticipant($conversation, $identity);

        $message = $this->messages->send(
            sender: $identity,
            conversation: $conversation,
            body: $request->input('body'),
            files: array_values($request->file('files', [])),
        );

        // FCM push to the receiver — after persistence + Ably, so push
        // failure never loses the message.
        $receiver = $conversation->type === Conversation::TYPE_DIRECT
            ? $conversation->activeParticipants()
                ->where('identity_id', '!=', $identity->id)
                ->first()?->identity
            : null;

        if ($receiver !== null) {
            $receiver->load('fcmTokens');
            $this->fcm->sendNewMessage($receiver, $message);
        }

        return (new MessageResource($message->load('sender', 'attachments')))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * Paginated message history for a conversation.
     */
    public function messages(Request $request, Conversation $conversation): AnonymousResourceCollection
    {
        $identity = $this->currentIdentityOrFail();
        $this->ensureParticipant($conversation, $identity);

        return MessageResource::collection(
            $this->messages->history(
                $conversation,
                $request->integer('before_id') ?: null,
                (int) $request->integer('limit', 50),
            ),
        );
    }

    /**
     * Mark all messages in a conversation as read for the caller.
     */
    public function markConversationRead(Conversation $conversation): JsonResponse
    {
        $identity = $this->currentIdentityOrFail();
        $this->ensureParticipant($conversation, $identity);

        $this->messages->markConversationRead($identity, $conversation);

        return response()->json(['message' => 'Marked as read.']);
    }

    /**
     * Typing indicator — broadcast over Ably, never persisted.
     */
    public function typing(TypingRequest $request, Conversation $conversation): JsonResponse
    {
        $identity = $this->currentIdentityOrFail();
        $this->ensureParticipant($conversation, $identity);

        $this->ably->publishTyping($identity, $conversation, (bool) $request->validated('is_typing'));

        return response()->json(['message' => 'ok']);
    }

    /**
     * Presence heartbeat — online by default; send is_online=false to go offline.
     */
    public function presence(Request $request): JsonResponse
    {
        $identity = $this->currentIdentityOrFail();
        $isOnline = $request->boolean('is_online', true);

        $presence = $isOnline
            ? $this->presence->heartbeat($identity)
            : $this->presence->goOffline($identity);

        return response()->json([
            'identity_id' => $identity->id,
            'is_online' => $presence->is_online,
            'last_seen_at' => $presence->last_seen_at?->toIso8601String(),
        ]);
    }

    /**
     * Presence of a specific identity (for the thread header's last-seen).
     */
    public function showPresence(ChatIdentity $identity): JsonResponse
    {
        $viewer = $this->currentIdentityOrFail();

        // You may only see presence of someone you share a conversation with.
        if (! $this->chat->sharesConversationWith($viewer, $identity)) {
            abort(403, 'Not allowed to view this presence.');
        }

        $presence = \App\Models\Presence::query()->firstOrCreate(
            ['identity_id' => $identity->id],
            ['is_online' => false, 'last_seen_at' => null],
        );

        return response()->json([
            'identity_id' => $identity->id,
            'is_online' => (bool) $presence->is_online,
            'last_seen_at' => $presence->last_seen_at?->toIso8601String(),
            'text' => app(\App\Services\PresenceService::class)->lastSeenText($presence),
        ]);
    }

    /**
     * Mark one incoming message as delivered for the recipient.
     */
    public function markMessageDelivered(Message $message): JsonResponse
    {
        $identity = $this->currentIdentityOrFail();
        $this->ensureParticipant($message->conversation, $identity);

        if ($message->sender_identity_id === $identity->id) {
            return response()->json(['message' => 'ok']);
        }

        $this->messages->markDelivered($message);

        return response()->json(['message' => 'ok']);
    }

    /**
     * Register (or refresh) an FCM device token for the current identity.
     */
    public function registerFcmToken(StoreFcmTokenRequest $request): JsonResponse
    {
        $identity = $this->currentIdentityOrFail();

        $this->fcm->registerToken(
            $identity,
            (string) $request->validated('token'),
            (string) $request->validated('device_type'),
        );

        return response()->json(['message' => 'Token registered.']);
    }

    /**
     * Remove an FCM device token (logout / device change).
     */
    public function revokeFcmToken(Request $request): JsonResponse
    {
        $identity = $this->currentIdentityOrFail();
        $this->fcm->revokeToken($identity, (string) $request->input('token'));

        return response()->json(['message' => 'Token revoked.']);
    }

    /**
     * Ably token request scoped to this identity's channels.
     *
     * @return array<string, mixed>
     */
    public function ablyToken(): array
    {
        return $this->ably->tokenRequestFor($this->currentIdentityOrFail());
    }

    private function ensureParticipant(Conversation $conversation, ChatIdentity $identity): void
    {
        if (! $this->chat->isParticipant($conversation, $identity)) {
            abort(403, 'You are not a participant of this conversation.');
        }
    }

    private function currentIdentityOrFail(): ChatIdentity
    {
        $identity = $this->currentIdentity();

        if ($identity === null) {
            abort(401, 'Unauthenticated.');
        }

        return $identity;
    }
}