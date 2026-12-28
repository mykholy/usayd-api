<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class LogoutRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'all_devices' => ['nullable', 'boolean'],
        ];
    }

    public function allDevices(): bool
    {
        return (bool) $this->validated('all_devices', false);
    }
}
