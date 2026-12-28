<?php

declare(strict_types=1);

namespace App\Modules\Classroom\Services;

use App\Modules\Classroom\Infrastructure\Models\LessonAttendance;
use App\Modules\Classroom\Infrastructure\Models\LessonReport;

final class LearnerProgressService
{
    /**
     * Summarize learner progress strictly from persisted Classroom records
     * (published lesson reports and attendance rows). Never returns mock data.
     *
     * @return array<string, mixed>
     */
    public function forLearner(int $learnerId): array
    {
        $attendanceRows = LessonAttendance::query()
            ->where('learner_id', $learnerId)
            ->get(['booking_id', 'status']);

        $attendanceCounts = [
            'present' => 0,
            'late' => 0,
            'absent' => 0,
            'excused' => 0,
        ];

        foreach ($attendanceRows as $row) {
            if (array_key_exists($row->status, $attendanceCounts)) {
                $attendanceCounts[$row->status]++;
            }
        }

        $publishedReports = LessonReport::query()
            ->where('learner_id', $learnerId)
            ->where('status', 'published')
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->get();

        $metricSums = [
            'memorization' => 0,
            'tajweed' => 0,
            'fluency' => 0,
            'participation' => 0,
        ];
        $metricCounts = [
            'memorization' => 0,
            'tajweed' => 0,
            'fluency' => 0,
            'participation' => 0,
        ];

        foreach ($publishedReports as $report) {
            $eval = is_array($report->evaluation_json) ? $report->evaluation_json : null;
            if ($eval === null) {
                continue;
            }
            foreach (array_keys($metricSums) as $metric) {
                if (isset($eval[$metric]) && is_numeric($eval[$metric])) {
                    $score = (int) $eval[$metric];
                    if ($score >= 1 && $score <= 5) {
                        $metricSums[$metric] += $score;
                        $metricCounts[$metric]++;
                    }
                }
            }
        }

        $averages = [];
        foreach (array_keys($metricSums) as $metric) {
            $averages[$metric] = $metricCounts[$metric] > 0
                ? round($metricSums[$metric] / $metricCounts[$metric], 2)
                : null;
        }

        $recent = $publishedReports->take(10)->map(fn (LessonReport $r): array => [
            'id' => (int) $r->id,
            'booking_id' => (int) $r->booking_id,
            'attendance_status' => $r->attendance_status,
            'summary' => $r->summary,
            'strengths' => $r->strengths,
            'next_steps' => $r->next_steps,
            'homework' => $r->homework,
            'evaluation' => $r->evaluation_json,
            'published_at' => $r->published_at?->toIso8601String(),
        ])->values()->all();

        $lessonsWithAttendance = $attendanceRows->count();
        $attendedCount = $attendanceCounts['present'] + $attendanceCounts['late'];

        return [
            'learner_id' => $learnerId,
            'totals' => [
                'lessons_recorded' => $lessonsWithAttendance,
                'attendance_present' => $attendanceCounts['present'],
                'attendance_late' => $attendanceCounts['late'],
                'attendance_absent' => $attendanceCounts['absent'],
                'attendance_excused' => $attendanceCounts['excused'],
                'attendance_rate' => $lessonsWithAttendance > 0
                    ? round(($attendedCount / $lessonsWithAttendance) * 100, 1)
                    : null,
                'published_reports_count' => $publishedReports->count(),
            ],
            'evaluation_averages' => $averages,
            'recent_reports' => $recent,
        ];
    }

    /**
     * Check whether a teacher has an existing report or attendance assignment with the learner.
     */
    public function teacherAssignedToLearner(int $teacherId, int $learnerId): bool
    {
        return LessonReport::query()
            ->where('teacher_id', $teacherId)
            ->where('learner_id', $learnerId)
            ->exists()
            || LessonAttendance::query()
                ->where('teacher_id', $teacherId)
                ->where('learner_id', $learnerId)
                ->exists();
    }
}
