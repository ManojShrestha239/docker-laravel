<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\ChatIdentity;
use App\Models\Conversation;
use App\Models\MobileUser;
use App\Models\User;
use App\Services\IdentityService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Auth;

/**
 * @mixin Conversation
 */
class ConversationResource extends JsonResource
{
    /**
     * The identity viewing this conversation (used to resolve the peer
     * display name for direct chats). Defaults to the active guard's user.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $viewer = $this->viewer();

        return [
            'id' => $this->id,
            'type' => $this->type,
            'name' => $this->name,
            'display_name' => $viewer !== null
                ? $this->displayName($viewer)
                : ($this->name ?? 'Direct chat'),
            'participants' => $this->whenLoaded('participants', fn () => $this->participants
                ->map(fn ($p): array => [
                    'identity_id' => $p->identity_id,
                    'role' => $p->role,
                    'joined_at' => $p->joined_at?->toIso8601String(),
                    'left_at' => $p->left_at?->toIso8601String(),
                    'identity' => $p->identity ? new ChatIdentityResource($p->identity) : null,
                ])),
            'unread_count' => (int) ($this->getAttribute('unread_count') ?? 0),
            'last_message' => $this->whenLoaded('last_message', fn () => $this->last_message
                ? new MessageResource($this->last_message)
                : null),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }

    public function viewer(): ?ChatIdentity
    {
        $user = Auth::user();

        if ($user === null) {
            return null;
        }

        $identityService = app(IdentityService::class);

        if ($user instanceof MobileUser) {
            return $identityService->forMobileUser((int) $user->getAuthIdentifier());
        }

        if ($user instanceof User) {
            return $identityService->forDashboardUser((int) $user->getAuthIdentifier());
        }

        return null;
    }
}