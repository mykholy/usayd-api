<?php

declare(strict_types=1);

namespace App\Modules\Teachers\Infrastructure\Providers;

use App\Modules\Teachers\Contracts\PublishedTeacherReader;
use App\Modules\Teachers\Infrastructure\Persistence\EloquentPublishedTeacherReader;
use Illuminate\Support\ServiceProvider;

final class TeachersServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(PublishedTeacherReader::class, EloquentPublishedTeacherReader::class);
    }
}
