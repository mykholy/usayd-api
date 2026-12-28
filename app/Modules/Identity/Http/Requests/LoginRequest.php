<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Requests;

use App\Modules\Identity\Application\DTOs\LoginData;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;

final class LoginRequest extends FormRequest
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

    public function rules(): array
    {
        return [
            'email' => 'required|email',
            'password' => 'required|string',
            'device_name' => 'nullable|string|max:64',
        ];
    }

    public function toDto(): LoginData
    {
        return new LoginData(
            $this->validated('email'),
            $this->validated('password'),
            $this->validated('device_name') ?? 'mobile',
            $this->ip() ?? '',
            $this->hasSession(),
        );
    }
}
