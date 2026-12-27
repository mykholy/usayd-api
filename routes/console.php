<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Idempotent lesson reminders (60-minute upcoming window; unique idempotency_key prevents duplicates).
Schedule::command('usayd:send-lesson-reminders', ['--minutes' => 60])
    ->everyFiveMinutes()
    ->withoutOverlapping(10)
    ->onOneServer();

// Poll pending transactional outbox rows and relay to Redis queues.
Schedule::command('usayd:outbox-worker', ['--once' => true, '--limit' => 100])
    ->everyMinute()
    ->withoutOverlapping(5)
    ->onOneServer();

// Prune expired Sanctum personal access tokens daily.
Schedule::command('sanctum:prune-expired', ['--hours' => 24])
    ->daily()
    ->withoutOverlapping(30)
    ->onOneServer();
