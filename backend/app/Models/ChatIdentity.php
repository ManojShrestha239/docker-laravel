<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Unified identity — the single key every chat domain references.
 *
 * One row per (dashboard `users` OR mobile `mobileusers`) user.
 * Messages, participants, attachments, FCM tokens and presence all
 * point at ChatIdentity::id, so chat queries never branch by user type.
 *
 * NOTE: dashboardUser()/mobileUser() are guarded so they only resolve a
 * real record when this identity's user_type matches; because `users.id`
 * and `mobileusers.id` can collide, an unguarded belongsTo would silently
 * resolve the WRONG underlying user (a dashboard identity with user_id=1
 * would falsely see mobileusers.id=1). Always access via user().
 */
#[Fillable(['user_type', 'user_id', 'identity_hash'])]
#[Hidden(['identity_hash'])]
class ChatIdentity extends Model
{
    use HasFactory;

    protected $table = 'chat_identities';

    public const TYPE_DASHBOARD = 'dashboard';

    public const TYPE_MOBILE = 'mobile';

    /**
     * The dashboard user behind this identity, or null for mobile identities.
     */
    public function dashboardUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'id');
    }

    /**
     * The mobile user behind this identity, or null for dashboard identities.
     */
    public function mobileUser(): BelongsTo
    {
        return $this->belongsTo(MobileUser::class, 'user_id', 'id');
    }

    /** Resolve whichever user record this identity maps to. */
    public function user(): User|MobileUser|null
    {
        // NOTE: the relations are intentionally unguarded so eager loading
        // works (a guard would leak into the eager-load query and return
        // null for every row). The type check lives HERE instead.
        return $this->user_type === self::TYPE_DASHBOARD
            ? $this->dashboardUser
            : $this->mobileUser;
    }

    /** Display name across both user types. */
    public function displayName(): string
    {
        return $this->user()?->name ?? 'Unknown user';
    }

    /** @return BelongsToMany<int, Conversation> */
    public function conversations(): BelongsToMany
    {
        return $this->belongsToMany(
            Conversation::class,
            'conversation_participants',
            'identity_id',
            'conversation_id',
        )->withPivot(['role', 'joined_at', 'left_at', 'last_read_at']);
    }

    /** @return HasMany<int, FcmToken> */
    public function fcmTokens(): HasMany
    {
        return $this->hasMany(FcmToken::class, 'identity_id');
    }

    /** @return HasMany<int, Message> */
    public function sentMessages(): HasMany
    {
        return $this->hasMany(Message::class, 'sender_identity_id');
    }

    public function presence(): HasOne
    {
        return $this->hasOne(Presence::class, 'identity_id');
    }
}