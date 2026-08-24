<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class MobileLoginRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'email' => ['required_without:phone', 'string', 'email', 'max:255'],
            'phone' => ['required_without:email', 'string', 'max:20'],
            'password' => ['required', 'string'],
        ];
    }
}