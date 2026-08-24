<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Services\MessageService;
use Illuminate\Foundation\Http\FormRequest;

class StoreMessageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'body' => ['nullable', 'string', 'max:10000'],
            // Up to 5 files, each up to 25 MB, ANY mime type.
            'files' => ['nullable', 'array', 'max:' . MessageService::MAX_ATTACHMENTS],
            'files.*' => ['required', 'file', 'max:' . (MessageService::MAX_ATTACHMENT_BYTES / 1024)],
        ];
    }

    public function messages(): array
    {
        return [
            'files.max' => 'You can attach at most ' . MessageService::MAX_ATTACHMENTS . ' files.',
            'files.*.max' => 'Each file must be 25 MB or smaller.',
        ];
    }

    /**
     * Ensure the body/files combination is valid (at least one present).
     */
    public function withValidator($validator): void
    {
        $validator->after(function ($validator): void {
            $body = $this->input('body');
            $files = $this->file('files', []);

            if (($body === null || $body === '') && (is_array($files) && $files === [])) {
                $validator->errors()->add('body', 'A message needs text and/or at least one file attachment.');
            }
        });
    }
}