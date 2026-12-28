<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Requests;

use App\Modules\Identity\Application\DTOs\RegisterData;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;

final class RegisterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $updates = [];
        if (is_string($this->input('email'))) {
            $updates['email'] = Str::lower(trim($this->input('email')));
        }
        if (is_string($this->input('phone'))) {
            $phone = preg_replace('/[\s\-()]+/', '', trim($this->input('phone'))) ?? '';
            $updates['phone'] = $phone === '' ? null : $phone;
        }
        if ($updates !== []) {
            $this->merge($updates);
        }
    }

    public function rules(): array
    {
        return [
            'name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255|unique:users,email',
            'password' => 'required|string|min:8',
            'phone' => ['nullable', 'string', 'max:30', 'regex:/^\+[1-9][0-9]{6,14}$/', 'unique:users,phone'],
            'locale' => 'nullable|string|in:ar,en',
            'device_name' => 'nullable|string|max:64',
        ];
    }

    public function toDto(): RegisterData
    {
        return new RegisterData(
            $this->validated('name'),
            $this->validated('email'),
            $this->validated('password'),
            $this->validated('phone'),
            $this->validated('locale') ?? 'ar',
            $this->validated('device_name') ?? 'mobile',
            $this->ip() ?? '',
            $this->hasSession(),
        );
    }
}
