<?php

declare(strict_types=1);

namespace App\Http\Controllers\Concerns;

use App\Models\ChatIdentity;
use App\Services\IdentityService;
use Illuminate\Foundation\Auth\User as Authenticatable;

/**
 * Resolve the unified chat identity for whichever guard is active.
 *
 * Dashboard requests land here with a session-authenticated `users` row;
 * mobile API requests with a JWT-authenticated `mobileusers` row. Both
 * funnel through IdentityService so chat code never branches by guard.
 */
trait CurrentIdentity
{
    /**
     * The ChatIdentity for the currently authenticated user, or null.
     */
    public function currentIdentity(): ?ChatIdentity
    {
        $user = auth()->user();

        if ($user === null || ! $user instanceof Authenticatable) {
            return null;
        }

        $identityService = app(IdentityService::class);

        if ($user instanceof \App\Models\MobileUser) {
            return $identityService->forMobileUser((int) $user->getAuthIdentifier());
        }

        // Dashboard user.
        return $identityService->forDashboardUser((int) $user->getAuthIdentifier());
    }
}