<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Message;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Message
 */
class MessageResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'conversation_id' => $this->conversation_id,
            'sender' => $this->whenLoaded('sender', fn () => new ChatIdentityResource($this->sender), [
                'id' => $this->sender_identity_id,
            ]),
            'receiver_identity_id' => $this->receiver_identity_id,
            'body' => $this->body,
            'type' => $this->type,
            'status' => $this->status,
            'attachments' => AttachmentResource::collection($this->whenLoaded('attachments') ?? collect()),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}