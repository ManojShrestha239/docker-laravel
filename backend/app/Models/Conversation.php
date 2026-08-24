<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A direct (1-to-1) or group conversation.
 *
 * Direct chats have exactly 2 participants and no name; group chats
 * have a name and 2+ participants of either user type.
 */
#[Fillable(['type', 'name', 'created_by_identity_id'])]
class Conversation extends Model
{
    use HasFactory;

    protected $table = 'conversations';

    public const TYPE_DIRECT = 'direct';

    public const TYPE_GROUP = 'group';

    /** @return HasMany<int, ConversationParticipant> */
    public function participants(): HasMany
    {
        return $this->hasMany(ConversationParticipant::class, 'conversation_id');
    }

    /** @return HasMany<int, Message> */
    public function messages(): HasMany
    {
        return $this->hasMany(Message::class, 'conversation_id');
    }

    /** @return HasMany<int, ConversationParticipant> */
    public function activeParticipants(): HasMany
    {
        return $this->participants()->whereNull('left_at');
    }

    /** The identity that created this conversation. */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(ChatIdentity::class, 'created_by_identity_id');
    }

    /** Display name: group name, or the peer's name for direct chats. */
    public function displayName(ChatIdentity $viewer): string
    {
        if ($this->type === self::TYPE_GROUP || $this->name !== null) {
            return $this->name ?? 'Group';
        }

        $peer = $this->participants()
            ->with('identity')
            ->get()
            ->first(fn(ConversationParticipant $p): bool => $p->identity_id !== $viewer->id);

        return $peer?->identity?->displayName() ?? 'Direct chat';
    }
}
