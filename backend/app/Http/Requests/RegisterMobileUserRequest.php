<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class RegisterMobileUserRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:mobileusers,email'],
            'phone' => ['nullable', 'string', 'max:20', 'unique:mobileusers,phone'],
            'password' => ['required', 'string', 'min:8'],
        ];
    }
}