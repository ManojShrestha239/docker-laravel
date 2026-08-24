<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreConversationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'type' => ['required', 'string', 'in:direct,group'],
            // Direct chat: the identity_id of the peer.
            'participant_identity_id' => ['required_if:type,direct', 'integer', 'exists:chat_identities,id'],
            // Group chat: name is required; optional peer identity ids.
            'name' => ['required_if:type,group', 'string', 'max:255'],
            'participant_identity_ids' => ['nullable', 'array', 'max:100'],
            'participant_identity_ids.*' => ['integer', 'exists:chat_identities,id'],
        ];
    }
}