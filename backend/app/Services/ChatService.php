<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ChatIdentity;
use App\Models\Conversation;
use App\Models\ConversationParticipant;
use App\Models\Message;
use App\Models\MobileUser;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Conversation lifecycle + the conversation list query.
 *
 * The list query is the performance-critical one: conversations for an
 * identity, each with its participant identities, its LATEST message and
 * an UNREAD count. Implemented in two steps (conversations, then last
 * messages) so there is no N+1.
 */
final class ChatService
{
    public function __construct(
        private readonly IdentityService $identities,
    ) {
    }

    /**
     * Find the existing direct conversation between two identities, or create one.
     * There can only ever be one direct conversation per identity pair.
     */
    public function findOrCreateDirect(ChatIdentity $first, ChatIdentity $second): Conversation
    {
        if ($first->id === $second->id) {
            throw new RuntimeException('A user cannot chat with themselves.');
        }

        $existing = $this->directBetween($first->id, $second->id);

        if ($existing !== null) {
            return $existing;
        }

        /** @var Conversation $conversation */
        $conversation = Conversation::query()->create([
            'type' => Conversation::TYPE_DIRECT,
            'created_by_identity_id' => $first->id,
        ]);

        $this->addParticipants($conversation, [$first, $second]);

        return $conversation;
    }

    /**
     * Direct conversation between exactly these two identities, if any.
     */
    private function directBetween(int $identityA, int $identityB): ?Conversation
    {
        $ids = [$identityA, $identityB];
        sort($ids);

        $twoParticipantIds = ConversationParticipant::query()
            ->whereNull('left_at')
            ->whereIn('identity_id', $ids)
            ->groupBy('conversation_id')
            ->havingRaw('COUNT(DISTINCT identity_id) = 2')
            ->pluck('conversation_id');

        if ($twoParticipantIds->isEmpty()) {
            return null;
        }

        return Conversation::query()
            ->where('type', Conversation::TYPE_DIRECT)
            ->whereIn('id', $twoParticipantIds)
            ->get()
            ->first(function (Conversation $conversation) use ($ids): bool {
                $participantIds = $this->participantIdentityIds($conversation);
                sort($participantIds);

                return $participantIds === $ids;
            });
    }

    /**
     * Create a group conversation (any user type can create).
     *
     * @param array<int, int> $participantIdentityIds
     */
    public function createGroup(ChatIdentity $creator, string $name, array $participantIdentityIds): Conversation
    {
        $participantIds = array_values(array_unique(array_merge([$creator->id], $participantIdentityIds)));

        /** @var Conversation $conversation */
        $conversation = Conversation::query()->create([
            'type' => Conversation::TYPE_GROUP,
            'name' => $name,
            'created_by_identity_id' => $creator->id,
        ]);

        $participants = ChatIdentity::query()->whereIn('id', $participantIds)->get();
        $this->addParticipants($conversation, $participants, $creator->id);

        return $conversation;
    }

    /**
     * @param iterable<ChatIdentity> $identities
     */
    public function addParticipants(Conversation $conversation, iterable $identities, ?int $adminIdentityId = null): void
    {
        foreach ($identities as $identity) {
            ConversationParticipant::query()->updateOrCreate(
                ['conversation_id' => $conversation->id, 'identity_id' => $identity->id],
                [
                    'role' => $adminIdentityId !== null && $identity->id === $adminIdentityId
                        ? ConversationParticipant::ROLE_ADMIN
                        : ConversationParticipant::ROLE_MEMBER,
                    'joined_at' => now(),
                    'left_at' => null,
                ],
            );
        }
    }

    /**
     * Search both user tables (dashboard + mobile) for identities by
     * name/email/phone. Used by the "start a chat" pickers.
     *
     * @return Collection<int, ChatIdentity>
     */
    public function searchIdentities(string $query, ?int $excludeIdentityId = null, int $limit = 20): Collection
    {
        $q = trim($query);

        if ($q === '') {
            return new Collection();
        }

        $like = '%' . $q . '%';

        $identityIds = [];

        $dashMatches = User::query()
            ->where(fn (Builder $b): Builder => $b->where('name', 'like', $like)->orWhere('email', 'like', $like))
            ->limit($limit)
            ->get();

        foreach ($dashMatches as $user) {
            $identity = $this->identities->forDashboardUser((int) $user->id);
            if ($excludeIdentityId === null || $identity->id !== $excludeIdentityId) {
                $identityIds[] = $identity->id;
            }
        }

        $mobileMatches = MobileUser::query()
            ->where(fn (Builder $b): Builder => $b
                ->where('name', 'like', $like)
                ->orWhere('email', 'like', $like)
                ->orWhere('phone', 'like', $like))
            ->limit($limit)
            ->get();

        foreach ($mobileMatches as $mobileUser) {
            $identity = $this->identities->forMobileUser((int) $mobileUser->id);
            if ($excludeIdentityId === null || $identity->id !== $excludeIdentityId) {
                $identityIds[] = $identity->id;
            }
        }

        if ($identityIds === []) {
            return new Collection();
        }

        /** @var Collection<int, ChatIdentity> $identities */
        $identities = ChatIdentity::query()
            ->whereIn('id', array_values(array_unique($identityIds)))
            ->with('dashboardUser', 'mobileUser')
            ->get();

        return $identities;
    }

    /**
     * @return array<int, int>
     */
    public function participantIdentityIds(Conversation $conversation): array
    {
        return $conversation->activeParticipants()->pluck('identity_id')->all();
    }

    /**
     * Active participants (left_at is null), eager-loaded with identity.
     *
     * @return Collection<int, ConversationParticipant>
     */
    public function participants(Conversation $conversation): Collection
    {
        return $conversation->activeParticipants()->with('identity')->get();
    }

    /**
     * Whether two identities share at least one active conversation.
     */
    public function sharesConversationWith(ChatIdentity $first, ChatIdentity $second): bool
    {
        $sharedIds = $first->conversations()
            ->wherePivotNull('left_at')
            ->pluck('conversations.id')
            ->all();

        if ($sharedIds === []) {
            return false;
        }

        return Conversation::query()
            ->whereIn('id', $sharedIds)
            ->whereHas('participants', function (\Illuminate\Database\Eloquent\Builder $q) use ($second): void {
                $q->where('identity_id', $second->id)->whereNull('left_at');
            })
            ->exists();
    }

    /** Whether the identity is an active participant of a conversation. */
    public function isParticipant(Conversation $conversation, ChatIdentity $identity): bool
    {
        return ConversationParticipant::query()
            ->where('conversation_id', $conversation->id)
            ->where('identity_id', $identity->id)
            ->whereNull('left_at')
            ->exists();
    }

    public function removeParticipant(Conversation $conversation, ChatIdentity $identity): void
    {
        ConversationParticipant::query()
            ->where('conversation_id', $conversation->id)
            ->where('identity_id', $identity->id)
            ->update(['left_at' => now()]);
    }

    /**
     * Leave a group (keeps history via left_at).
     */
    public function leaveGroup(Conversation $conversation, ChatIdentity $identity): void
    {
        if ($conversation->type !== Conversation::TYPE_GROUP) {
            throw new RuntimeException('Cannot leave a direct conversation.');
        }

        $this->removeParticipant($conversation, $identity);
    }

    /**
     * The conversation list for one identity.
     *
     * Step 1 — conversations they participate in, with:
     *   unread_count    = messages newer than their last_read_at, not sent by them
     *   last_message_id = latest message id in the conversation
     * Step 2 — fetch those last messages (with attachments) in ONE query and
     *   attach as the `last_message` relation.
     *
     * Result is ordered by last activity (newest conversation first).
     *
     * @return Collection<int, Conversation>
     */
    public function listForIdentity(ChatIdentity $identity): Collection
    {
        $lastMessageId = Message::query()
            ->selectRaw('MAX(id)')
            ->whereColumn('conversation_id', 'conversations.id');

        // Unread = messages in the conversation, not sent by me, and after
        // my last_read_at. Handles NULL last_read_at (never read → all unread).
        $unreadCount = Message::query()
            ->selectRaw('COUNT(*)')
            ->whereColumn('conversation_id', 'conversations.id')
            ->where('sender_identity_id', '!=', $identity->id)
            ->where(function ($q) use ($identity): void {
                $q->whereNull('created_at')
                    ->orWhereNotExists(function ($sub) use ($identity): void {
                        $sub->selectRaw('1')
                            ->from('conversation_participants as cp2')
                            ->whereColumn('cp2.conversation_id', 'conversations.id')
                            ->where('cp2.identity_id', $identity->id)
                            ->whereColumn('messages.created_at', '<=', 'cp2.last_read_at');
                    });
            });

        /** @var Collection<int, Conversation> $conversations */
        $conversations = Conversation::query()
            ->with(['participants.identity'])
            ->whereHas('activeParticipants', fn (Builder $q): Builder => $q->where('identity_id', $identity->id))
            ->select('conversations.*')
            ->selectSub($lastMessageId, 'last_message_id')
            ->selectSub($unreadCount, 'unread_count')
            ->orderByDesc(
                DB::raw('COALESCE((SELECT m3.created_at FROM messages m3 WHERE m3.conversation_id = conversations.id ORDER BY m3.created_at DESC LIMIT 1), conversations.created_at)'),
            )
            ->get();

        $lastMessageIds = $conversations
            ->map(static fn (Conversation $c): ?int => $c->getAttribute('last_message_id'))
            ->filter()
            ->values()
            ->all();

        $lastMessages = Message::query()
            ->with(['attachments', 'sender'])
            ->whereIn('id', $lastMessageIds)
            ->get()
            ->keyBy('id');

        foreach ($conversations as $conversation) {
            $conversation->setRelation(
                'last_message',
                $lastMessages->get((int) $conversation->getAttribute('last_message_id')),
            );
        }

        return $conversations;
    }
}