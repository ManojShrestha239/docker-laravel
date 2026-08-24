<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Membership of an identity in a conversation, plus the per-participant
 * read-receipt anchor (`last_read_at`) and group role.
 */
#[Fillable([
    'conversation_id',
    'identity_id',
    'role',
    'joined_at',
    'left_at',
    'last_read_at',
])]
class ConversationParticipant extends Model
{
    use HasFactory;

    protected $table = 'conversation_participants';

    public const ROLE_MEMBER = 'member';

    public const ROLE_ADMIN = 'admin';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'joined_at' => 'datetime',
            'left_at' => 'datetime',
            'last_read_at' => 'datetime',
        ];
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class, 'conversation_id');
    }

    public function identity(): BelongsTo
    {
        return $this->belongsTo(ChatIdentity::class, 'identity_id');
    }
}