<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A permanent chat message (text or file).
 *
 * For direct chats, receiver_identity_id holds the peer; for group chats
 * it is null (receiver = the whole conversation).
 */
#[Fillable([
    'conversation_id',
    'sender_identity_id',
    'receiver_identity_id',
    'body',
    'type',
    'status',
])]
class Message extends Model
{
    use HasFactory;

    protected $table = 'messages';

    public const TYPE_TEXT = 'text';

    public const TYPE_FILE = 'file';

    public const STATUS_SENT = 'sent';

    public const STATUS_DELIVERED = 'delivered';

    public const STATUS_READ = 'read';

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class, 'conversation_id');
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(ChatIdentity::class, 'sender_identity_id');
    }

    public function receiver(): BelongsTo
    {
        return $this->belongsTo(ChatIdentity::class, 'receiver_identity_id');
    }

    /** @return HasMany<int, MessageAttachment> */
    public function attachments(): HasMany
    {
        return $this->hasMany(MessageAttachment::class, 'message_id');
    }
}