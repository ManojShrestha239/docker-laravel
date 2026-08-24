<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ChatIdentity;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\MessageAttachment;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Message lifecycle: persist, attach files, broadcast over Ably,
 * update read-receipt status, and return paginated history.
 */
final class MessageService
{
    public const MAX_ATTACHMENTS = 5;

    public const MAX_ATTACHMENT_BYTES = 25 * 1024 * 1024; // 25 MB

    public function __construct(
        private readonly AblyService $ably,
    ) {
    }

    /**
     * Send a text and/or file message. Files go to the `public` disk
     * (storage/app/public/chat/{conversationId}/...) so they get browser
     * URLs via `storage:link`. In production, swap to S3.
     *
     * @param array<int, UploadedFile> $files
     */
    public function send(
        ChatIdentity $sender,
        Conversation $conversation,
        ?string $body = null,
        array $files = [],
        ?ChatIdentity $receiver = null,
    ): Message {
        $this->validatePayload($body, $files);

        /** @var Message $message */
        $message = Message::query()->create([
            'conversation_id' => $conversation->id,
            'sender_identity_id' => $sender->id,
            'receiver_identity_id' => $receiver?->id ?? ($conversation->type === Conversation::TYPE_DIRECT
                ? $this->peerOf($conversation, $sender)?->id
                : null),
            'body' => $body,
            'type' => $files !== [] ? Message::TYPE_FILE : Message::TYPE_TEXT,
            'status' => Message::STATUS_SENT,
        ]);

        $this->attachFiles($message, $files);

        $message->load('attachments');

        // Real-time broadcast + push happen after persistence, so a failed
        // Ably/FCM call never loses the message.
        $this->ably->publishNewMessage($message);

        return $message;
    }

    /**
     * @param array<int, UploadedFile> $files
     */
    private function validatePayload(?string $body, array $files): void
    {
        if ($body === null && $files === []) {
            throw new InvalidArgumentException('A message needs text and/or at least one file.');
        }

        if (count($files) > self::MAX_ATTACHMENTS) {
            throw new InvalidArgumentException('Maximum ' . self::MAX_ATTACHMENTS . ' files per message.');
        }

        foreach ($files as $file) {
            if ($file->getSize() > self::MAX_ATTACHMENT_BYTES) {
                throw new InvalidArgumentException(
                    'File "' . $file->getClientOriginalName() . '" exceeds the 25 MB limit.',
                );
            }
        }
    }

    /**
     * @param array<int, UploadedFile> $files
     */
    private function attachFiles(Message $message, array $files): void
    {
        foreach ($files as $file) {
            $storedPath = $file->store('chat/' . $message->conversation_id, 'public');

            if ($storedPath === false) {
                throw new RuntimeException('Could not store upload "' . $file->getClientOriginalName() . '".');
            }

            MessageAttachment::query()->create([
                'message_id' => $message->id,
                'file_path' => $storedPath,
                'original_name' => $file->getClientOriginalName(),
                'mime_type' => $file->getMimeType() ?? 'application/octet-stream',
                'size' => $file->getSize(),
            ]);
        }
    }

    /**
     * Mark one message as delivered for the recipient (status sent → delivered).
     */
    public function markDelivered(Message $message): Message
    {
        if ($message->status === Message::STATUS_SENT) {
            $message->update(['status' => Message::STATUS_DELIVERED]);
            $this->publishStatus($message);
        }

        return $message->refresh();
    }

    /**
     * Mark one message as read.
     */
    public function markRead(Message $message): Message
    {
        if (in_array($message->status, [Message::STATUS_SENT, Message::STATUS_DELIVERED], true)) {
            $message->update(['status' => Message::STATUS_READ]);
            $this->publishStatus($message);
        }

        return $message->refresh();
    }

    /**
     * Mark EVERYTHING in a conversation as read for this identity:
     *  - bumps the participant's last_read_at anchor,
     *  - for direct chats, also flips status of messages from the peer to 'read'.
     *
     * @return int number of messages newly marked read
     */
    public function markConversationRead(ChatIdentity $identity, Conversation $conversation): int
    {
        $participant = $conversation->activeParticipants()
            ->where('identity_id', $identity->id)
            ->first();

        if ($participant === null) {
            throw new RuntimeException('Identity is not a participant.');
        }

        $participant->update(['last_read_at' => now()]);

        if ($conversation->type === Conversation::TYPE_DIRECT) {
            $updated = Message::query()
                ->where('conversation_id', $conversation->id)
                ->where('sender_identity_id', '!=', $identity->id)
                ->where('status', '!=', Message::STATUS_READ)
                ->update(['status' => Message::STATUS_READ]);

            // Broadcast one status event per affected message (chat may be
            // closed on the sender side, so no point skipping).
            Message::query()
                ->where('conversation_id', $conversation->id)
                ->where('sender_identity_id', '!=', $identity->id)
                ->where('status', Message::STATUS_READ)
                ->orderByDesc('id')
                ->limit(50)
                ->get()
                ->each(fn (Message $m): bool => (bool) $this->publishStatus($m));

            return $updated;
        }

        return 0;
    }

    /**
     * Paginated history (oldest page first, `limit` newest messages asked
     * for, cursor: before message id for older pages).
     *
     * @return Collection<int, Message>
     */
    public function history(Conversation $conversation, ?int $beforeId = null, int $limit = 50): Collection
    {
        /** @var Collection<int, Message> $messages */
        $messages = Message::query()
            ->with(['attachments', 'sender'])
            ->where('conversation_id', $conversation->id)
            ->when($beforeId !== null, fn ($q) => $q->where('id', '<', $beforeId))
            ->orderByDesc('id')
            ->limit(max(1, min($limit, 100)))
            ->get()
            ->reverse()
            ->values();

        return $messages;
    }

    private function publishStatus(Message $message): void
    {
        $this->ably->publishStatusUpdate($message);
    }

    /**
     * The other participant in a direct conversation, if any.
     */
    private function peerOf(Conversation $conversation, ChatIdentity $sender): ?ChatIdentity
    {
        if ($conversation->type !== Conversation::TYPE_DIRECT) {
            return null;
        }

        return ChatIdentity::query()
            ->whereIn('id', $conversation->activeParticipants()->pluck('identity_id'))
            ->where('id', '!=', $sender->id)
            ->first();
    }
}