<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Requests;

use App\Modules\Identity\Application\DTOs\PasswordResetConfirmData;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;

final class ResetPasswordRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('email'))) {
            $this->merge(['email' => Str::lower(trim($this->input('email')))]);
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'email', 'max:255'],
            'token' => ['required', 'string', 'min:32', 'max:128'],
            'password' => ['required', 'string', 'min:8', 'max:128'],
            'password_confirmation' => ['sometimes', 'string', 'same:password'],
        ];
    }

    public function toDto(): PasswordResetConfirmData
    {
        return new PasswordResetConfirmData(
            email: (string) $this->validated('email'),
            token: (string) $this->validated('token'),
            password: (string) $this->validated('password'),
            ip: $this->ip() ?? '',
        );
    }
}
