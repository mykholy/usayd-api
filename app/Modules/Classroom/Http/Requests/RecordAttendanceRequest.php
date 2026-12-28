<?php

declare(strict_types=1);

namespace App\Modules\Classroom\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class RecordAttendanceRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null && ($user->isTeacher() || $user->isAdmin());
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'status' => ['required', 'string', 'in:present,absent,late,excused'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
