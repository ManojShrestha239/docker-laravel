<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\ChatIdentity;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin ChatIdentity
 */
class ChatIdentityResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'user_type' => $this->user_type,
            'user_id' => $this->user_id,
            'name' => $this->displayName(),
        ];
    }
}