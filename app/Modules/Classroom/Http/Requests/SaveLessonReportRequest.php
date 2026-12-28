<?php

declare(strict_types=1);

namespace App\Modules\Classroom\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class SaveLessonReportRequest extends FormRequest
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
            'summary' => ['required', 'string', 'min:1', 'max:5000'],
            'strengths' => ['nullable', 'string', 'max:2000'],
            'next_steps' => ['nullable', 'string', 'max:2000'],
            'homework' => ['nullable', 'string', 'max:2000'],
            'attendance_status' => ['required', 'string', 'in:present,late,absent,excused'],
            'status' => ['required', 'string', 'in:draft,published'],
            'expected_revision' => ['nullable', 'integer', 'min:0'],
            'evaluation' => ['nullable', 'array'],
            'evaluation.memorization' => ['nullable', 'integer', 'between:1,5'],
            'evaluation.tajweed' => ['nullable', 'integer', 'between:1,5'],
            'evaluation.fluency' => ['nullable', 'integer', 'between:1,5'],
            'evaluation.participation' => ['nullable', 'integer', 'between:1,5'],
            'evaluation.passages' => ['nullable', 'array', 'max:20'],
            'evaluation.passages.*.label' => ['required_with:evaluation.passages', 'string', 'min:1', 'max:120'],
            'evaluation.passages.*.rating' => ['nullable', 'string', 'in:needs_review,developing,good,excellent'],
        ];
    }
}
