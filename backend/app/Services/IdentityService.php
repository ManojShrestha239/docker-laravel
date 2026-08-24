<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ChatIdentity;
use Illuminate\Support\Str;

/**
 * Single choke point for mapping dashboard/mobile users → chat_identities.
 *
 * Every controller/service that needs "the identity of the current user" goes
 * through resolve(), which creates the identity row on first use.
 */
final class IdentityService
{
    /**
     * Resolve a ChatIdentity for a concrete user; creates one if missing.
     */
    public function resolve(string $userType, int $userId): ChatIdentity
    {
        $identity = ChatIdentity::query()
            ->where('user_type', $userType)
            ->where('user_id', $userId)
            ->first();

        if ($identity !== null) {
            return $identity;
        }

        return ChatIdentity::query()->create([
            'user_type' => $userType,
            'user_id' => $userId,
            // Identity hash: stable per underlying user, not the row id.
            'identity_hash' => hash('sha256', $userType . ':' . $userId),
        ]);
    }

    /**
     * Identity of the currently authenticated dashboard (session) user.
     */
    public function forDashboardUser(int $userId): ChatIdentity
    {
        return $this->resolve(ChatIdentity::TYPE_DASHBOARD, $userId);
    }

    /**
     * Identity of the currently authenticated mobile (JWT) user.
     */
    public function forMobileUser(int $mobileUserId): ChatIdentity
    {
        return $this->resolve(ChatIdentity::TYPE_MOBILE, $mobileUserId);
    }
}