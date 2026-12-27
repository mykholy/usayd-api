<?php

declare(strict_types=1);

namespace App\Modules\Classroom\Infrastructure\Providers;

use App\Modules\Classroom\Application\Ports\LessonReportReader;
use App\Modules\Classroom\Application\Ports\TeacherReportWriter;
use App\Modules\Classroom\Infrastructure\Persistence\EloquentLessonReportReader;
use App\Modules\Classroom\Infrastructure\Persistence\EloquentTeacherReportWriter;
use Illuminate\Support\ServiceProvider;

final class ClassroomServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(LessonReportReader::class, EloquentLessonReportReader::class);
        $this->app->bind(TeacherReportWriter::class, EloquentTeacherReportWriter::class);
    }
}
