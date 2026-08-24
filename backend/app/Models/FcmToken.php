<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A registered FCM device token for an identity (web / android / ios).
 */
#[Fillable(['identity_id', 'token', 'device_type'])]
class FcmToken extends Model
{
    use HasFactory;

    protected $table = 'fcm_tokens';

    public const DEVICE_WEB = 'web';

    public const DEVICE_ANDROID = 'android';

    public const DEVICE_IOS = 'ios';

    public function identity(): BelongsTo
    {
        return $this->belongsTo(ChatIdentity::class, 'identity_id');
    }
}