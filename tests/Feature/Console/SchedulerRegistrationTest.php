<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

final class SchedulerRegistrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_expected_tasks_are_registered_with_overlap_protection(): void
    {
        $schedule = $this->app->make(Schedule::class);
        $events = $schedule->events();

        $commands = array_map(fn ($e): string => (string) $e->command, $events);
        $joined = implode("\n", $commands);

        $this->assertStringContainsString('usayd:send-lesson-reminders', $joined);
        $this->assertStringContainsString('usayd:outbox-worker', $joined);
        $this->assertStringContainsString('sanctum:prune-expired', $joined);

        foreach ($events as $event) {
            if (str_contains((string) $event->command, 'usayd:') || str_contains((string) $event->command, 'sanctum:prune-expired')) {
                $this->assertTrue($event->withoutOverlapping, "Expected withoutOverlapping on {$event->command}");
                $this->assertTrue($event->onOneServer, "Expected onOneServer on {$event->command}");
            }
        }

        $exitCode = Artisan::call('schedule:list');
        $this->assertSame(0, $exitCode);
        $output = Artisan::output();
        $this->assertStringContainsString('usayd:send-lesson-reminders', $output);
        $this->assertStringContainsString('usayd:outbox-worker', $output);
        $this->assertStringContainsString('sanctum:prune-expired', $output);
    }

    public function test_schedule_run_exits_cleanly(): void
    {
        $this->assertSame(0, Artisan::call('schedule:run'));
    }
}
