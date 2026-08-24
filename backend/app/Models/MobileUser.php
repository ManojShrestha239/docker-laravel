<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\MobileUserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Tymon\JWTAuth\Contracts\JWTSubject;

/**
 * Mobile user — JWT-authenticated (api guard, tymon/jwt-auth).
 *
 * Maps to a unified chat identity via ChatIdentity (user_type='mobile').
 */
#[Fillable(['name', 'email', 'phone', 'password', 'email_verified_at'])]
#[Hidden(['password', 'remember_token'])]
class MobileUser extends Authenticatable implements JWTSubject
{
    /** @use HasFactory<MobileUserFactory> */
    use HasFactory, Notifiable;

    protected $table = 'mobileusers';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    /**
     * The unified chat identity for this mobile user.
     */
    public function chatIdentity(): HasOne
    {
        return $this->hasOne(ChatIdentity::class, 'user_id', 'id')
            ->where('user_type', 'mobile');
    }

    /**
     * Tymon JWT: the model attribute that identifies the subject.
     */
    public function getJWTIdentifier(): mixed
    {
        return $this->getKey();
    }

    /**
     * Tymon JWT: custom claims to embed in the token.
     *
     * @return array<string, mixed>
     */
    public function getJWTCustomClaims(): array
    {
        return [
            'user_type' => 'mobile',
        ];
    }
}