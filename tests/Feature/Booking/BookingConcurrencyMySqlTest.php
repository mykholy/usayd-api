<?php

declare(strict_types=1);

namespace Tests\Feature\Booking;

use App\Models\User;
use App\Modules\Booking\Infrastructure\Models\AvailabilitySlot;
use App\Modules\Booking\Infrastructure\Models\Booking;
use App\Modules\Catalog\Infrastructure\Models\Program;
use App\Modules\Payments\Domain\SubscriptionState;
use App\Modules\Payments\Infrastructure\Models\Subscription;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Real multi-process MySQL InnoDB concurrency verification for bookings, credits,
 * rescheduling, and teacher availability overlap protection.
 *
 * Uses committed rows (no RefreshDatabase wrapper) cleaned up in tearDown so
 * independent PHP child processes contend on real InnoDB row locks and constraints.
 */
final class BookingConcurrencyMySqlTest extends TestCase
{
    /** @var list<int> */
    private array $userIds = [];

    /** @var list<int> */
    private array $programIds = [];

    protected function setUp(): void
    {
        parent::setUp();
        self::assertSame('mysql', DB::connection()->getDriverName());
    }

    protected function tearDown(): void
    {
        try {
            if ($this->userIds !== []) {
                DB::table('personal_access_tokens')->where('tokenable_type', User::class)->whereIn('tokenable_id', $this->userIds)->delete();
                DB::table('bookings')->whereIn('learner_id', $this->userIds)->orWhereIn('teacher_id', $this->userIds)->delete();
                DB::table('availability_slots')->whereIn('teacher_id', $this->userIds)->delete();
                DB::table('subscriptions')->whereIn('learner_id', $this->userIds)->delete();
                DB::table('users')->whereIn('id', $this->userIds)->delete();
            }
            if ($this->programIds !== []) {
                DB::table('programs')->whereIn('id', $this->programIds)->delete();
            }
        } finally {
            parent::tearDown();
        }
    }

    private function makeUser(string $role): User
    {
        $u = User::factory()->create(['role' => $role, 'status' => 'active']);
        $this->userIds[] = (int) $u->id;

        return $u;
    }

    private function tokenFor(User $user): string
    {
        return $user->createToken('conc-test', ['access-api'])->plainTextToken;
    }

    private function makeProgram(): Program
    {
        $p = Program::query()->create([
            'slug' => 'conc-'.bin2hex(random_bytes(4)),
            'title_ar' => 'توازي',
            'title_en' => 'Concurrency',
            'summary_ar' => 'س',
            'summary_en' => 'S',
            'description_ar' => 'د',
            'description_en' => 'D',
            'level' => 'beginner',
            'audience' => 'adult',
            'duration_minutes' => 45,
            'is_published' => true,
        ]);
        $this->programIds[] = (int) $p->id;

        return $p;
    }

    /** @return list<array<string, mixed>> */
    private function runWorkers(array $scripts): array
    {
        $processes = [];
        $basePath = base_path();
        $env = array_merge($_ENV, $_SERVER, [
            'APP_ENV' => 'testing',
            'DB_CONNECTION' => (string) config('database.default'),
            'DB_DATABASE' => (string) config('database.connections.mysql.database'),
            'DB_HOST' => (string) config('database.connections.mysql.host'),
            'DB_PORT' => (string) config('database.connections.mysql.port'),
            'DB_USERNAME' => (string) config('database.connections.mysql.username'),
            'DB_PASSWORD' => (string) config('database.connections.mysql.password'),
        ]);

        foreach ($scripts as $code) {
            $p = new Process(['php', '-r', $code], $basePath, $env);
            $p->start();
            $processes[] = $p;
        }

        $results = [];
        foreach ($processes as $p) {
            $p->wait();
            $this->assertSame(0, $p->getExitCode(), 'Child failed: '.$p->getErrorOutput().' '.$p->getOutput());
            $decoded = json_decode(trim($p->getOutput()), true);
            $this->assertIsArray($decoded, 'Invalid JSON from child: '.$p->getOutput());
            $results[] = $decoded;
        }

        return $results;
    }

    private function workerRequestScript(string $method, string $uri, string $token, array $payload): string
    {
        $base = var_export(base_path(), true);
        $methodExport = var_export($method, true);
        $uriExport = var_export($uri, true);
        $authExport = var_export("Bearer {$token}", true);
        $bodyExport = var_export(json_encode($payload, JSON_THROW_ON_ERROR), true);

        return "require {$base}.'/vendor/autoload.php';"
            ."\$app = require {$base}.'/bootstrap/app.php';"
            .'$kernel = $app->make(Illuminate\\Contracts\\Http\\Kernel::class);'
            .'$app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();'
            ."\$req = Illuminate\\Http\\Request::create({$uriExport}, {$methodExport}, [], [], [], ["
            ."'HTTP_ACCEPT' => 'application/json',"
            ."'CONTENT_TYPE' => 'application/json',"
            ."'HTTP_AUTHORIZATION' => {$authExport},"
            ."], {$bodyExport});"
            .'$res = $kernel->handle($req);'
            ."echo json_encode(['status' => \$res->getStatusCode(), 'body' => json_decode(\$res->getContent(), true)]);";
    }

    public function test_two_learners_racing_same_slot_produce_exactly_one_booking_and_one_debit(): void
    {
        $prog = $this->makeProgram();
        $teacher = $this->makeUser('teacher');
        $l1 = $this->makeUser('learner');
        $l2 = $this->makeUser('learner');
        $start = now()->utc()->addDays(5)->startOfHour();
        $slot = AvailabilitySlot::query()->create(['teacher_id' => $teacher->id, 'program_id' => $prog->id, 'starts_at' => $start, 'ends_at' => $start->copy()->addMinutes(45), 'status' => 'open']);
        $sub1 = Subscription::query()->create(['learner_id' => $l1->id, 'program_id' => $prog->id, 'plan_code' => 'eg-8', 'status' => SubscriptionState::Active->value, 'credits_remaining' => 2, 'currency_code' => 'EGP']);
        $sub2 = Subscription::query()->create(['learner_id' => $l2->id, 'program_id' => $prog->id, 'plan_code' => 'eg-8', 'status' => SubscriptionState::Active->value, 'credits_remaining' => 2, 'currency_code' => 'EGP']);

        $scripts = [
            $this->workerRequestScript('POST', '/api/v1/bookings', $this->tokenFor($l1), ['slot_id' => $slot->id, 'subscription_id' => $sub1->id]),
            $this->workerRequestScript('POST', '/api/v1/bookings', $this->tokenFor($l2), ['slot_id' => $slot->id, 'subscription_id' => $sub2->id]),
        ];

        $results = $this->runWorkers($scripts);
        $statuses = array_column($results, 'status');
        sort($statuses);

        $this->assertSame([201, 409], $statuses, json_encode($results));
        $this->assertSame(1, Booking::query()->where('slot_id', $slot->id)->where('status', '!=', 'cancelled')->count());
        $this->assertSame('reserved', $slot->fresh()->status);
        $this->assertSame(3, (int) $sub1->fresh()->credits_remaining + (int) $sub2->fresh()->credits_remaining);
    }

    public function test_same_learner_racing_two_slots_with_one_credit_never_goes_negative(): void
    {
        $prog = $this->makeProgram();
        $teacher = $this->makeUser('teacher');
        $learner = $this->makeUser('learner');
        $token = $this->tokenFor($learner);
        $base = now()->utc()->addDays(6)->startOfHour();
        $s1 = AvailabilitySlot::query()->create(['teacher_id' => $teacher->id, 'program_id' => $prog->id, 'starts_at' => $base, 'ends_at' => $base->copy()->addMinutes(45), 'status' => 'open']);
        $s2 = AvailabilitySlot::query()->create(['teacher_id' => $teacher->id, 'program_id' => $prog->id, 'starts_at' => $base->copy()->addHours(2), 'ends_at' => $base->copy()->addHours(2)->addMinutes(45), 'status' => 'open']);
        $sub = Subscription::query()->create(['learner_id' => $learner->id, 'program_id' => $prog->id, 'plan_code' => 'eg-1', 'status' => SubscriptionState::Active->value, 'credits_remaining' => 1, 'currency_code' => 'EGP']);

        $scripts = [
            $this->workerRequestScript('POST', '/api/v1/bookings', $token, ['slot_id' => $s1->id, 'subscription_id' => $sub->id]),
            $this->workerRequestScript('POST', '/api/v1/bookings', $token, ['slot_id' => $s2->id, 'subscription_id' => $sub->id]),
        ];

        $results = $this->runWorkers($scripts);
        $statuses = array_column($results, 'status');
        sort($statuses);

        $this->assertSame([201, 409], $statuses, json_encode($results));
        $this->assertSame(0, (int) $sub->fresh()->credits_remaining);
        $this->assertSame(1, Booking::query()->where('learner_id', $learner->id)->where('status', '!=', 'cancelled')->count());
    }

    public function test_concurrent_overlapping_availability_inserts_produce_one_201_and_one_409(): void
    {
        $prog = $this->makeProgram();
        $teacher = $this->makeUser('teacher');
        $token = $this->tokenFor($teacher);
        $start = now()->utc()->addDays(7)->startOfHour();
        $end = $start->copy()->addMinutes(45);
        $payload = ['starts_at' => $start->toIso8601String(), 'ends_at' => $end->toIso8601String(), 'program_id' => $prog->id];

        $scripts = [
            $this->workerRequestScript('POST', '/api/v1/teacher/availability', $token, $payload),
            $this->workerRequestScript('POST', '/api/v1/teacher/availability', $token, $payload),
        ];

        $results = $this->runWorkers($scripts);
        $statuses = array_column($results, 'status');
        sort($statuses);

        $this->assertSame([201, 409], $statuses, json_encode($results));
        $this->assertSame(1, AvailabilitySlot::query()->where('teacher_id', $teacher->id)->count());
    }

    public function test_concurrent_reschedules_to_same_slot_produce_one_200_and_one_409(): void
    {
        $prog = $this->makeProgram();
        $teacher = $this->makeUser('teacher');
        $l1 = $this->makeUser('learner');
        $l2 = $this->makeUser('learner');
        $base = now()->utc()->addDays(8)->startOfHour();

        $s1 = AvailabilitySlot::query()->create(['teacher_id' => $teacher->id, 'program_id' => $prog->id, 'starts_at' => $base, 'ends_at' => $base->copy()->addMinutes(45), 'status' => 'reserved']);
        $s2 = AvailabilitySlot::query()->create(['teacher_id' => $teacher->id, 'program_id' => $prog->id, 'starts_at' => $base->copy()->addHours(2), 'ends_at' => $base->copy()->addHours(2)->addMinutes(45), 'status' => 'reserved']);
        $target = AvailabilitySlot::query()->create(['teacher_id' => $teacher->id, 'program_id' => $prog->id, 'starts_at' => $base->copy()->addHours(4), 'ends_at' => $base->copy()->addHours(4)->addMinutes(45), 'status' => 'open']);

        $b1 = Booking::query()->create(['learner_id' => $l1->id, 'teacher_id' => $teacher->id, 'slot_id' => $s1->id, 'program_id' => $prog->id, 'starts_at' => $s1->starts_at, 'ends_at' => $s1->ends_at, 'status' => 'confirmed']);
        $b2 = Booking::query()->create(['learner_id' => $l2->id, 'teacher_id' => $teacher->id, 'slot_id' => $s2->id, 'program_id' => $prog->id, 'starts_at' => $s2->starts_at, 'ends_at' => $s2->ends_at, 'status' => 'confirmed']);

        $scripts = [
            $this->workerRequestScript('POST', "/api/v1/bookings/{$b1->id}/reschedule", $this->tokenFor($l1), ['slot_id' => $target->id]),
            $this->workerRequestScript('POST', "/api/v1/bookings/{$b2->id}/reschedule", $this->tokenFor($l2), ['slot_id' => $target->id]),
        ];

        $results = $this->runWorkers($scripts);
        $statuses = array_column($results, 'status');
        sort($statuses);

        $this->assertSame([200, 409], $statuses, json_encode($results));
        $this->assertSame(1, Booking::query()->where('slot_id', $target->id)->where('status', '!=', 'cancelled')->count());
        $this->assertSame('reserved', $target->fresh()->status);
    }

    public function test_concurrent_double_cancel_restores_credit_exactly_once(): void
    {
        $prog = $this->makeProgram();
        $teacher = $this->makeUser('teacher');
        $learner = $this->makeUser('learner');
        $token = $this->tokenFor($learner);
        $start = now()->utc()->addDays(9)->startOfHour();
        $slot = AvailabilitySlot::query()->create(['teacher_id' => $teacher->id, 'program_id' => $prog->id, 'starts_at' => $start, 'ends_at' => $start->copy()->addMinutes(45), 'status' => 'reserved']);
        $sub = Subscription::query()->create(['learner_id' => $learner->id, 'program_id' => $prog->id, 'plan_code' => 'eg-8', 'status' => SubscriptionState::Active->value, 'credits_remaining' => 1, 'currency_code' => 'EGP']);
        $booking = Booking::query()->create(['learner_id' => $learner->id, 'teacher_id' => $teacher->id, 'slot_id' => $slot->id, 'program_id' => $prog->id, 'subscription_id' => $sub->id, 'starts_at' => $slot->starts_at, 'ends_at' => $slot->ends_at, 'status' => 'confirmed']);

        $scripts = [
            $this->workerRequestScript('POST', "/api/v1/bookings/{$booking->id}/cancel", $token, ['reason' => 'race-1']),
            $this->workerRequestScript('POST', "/api/v1/bookings/{$booking->id}/cancel", $token, ['reason' => 'race-2']),
        ];

        $results = $this->runWorkers($scripts);
        $statuses = array_column($results, 'status');
        sort($statuses);

        $this->assertSame([200, 409], $statuses, json_encode($results));
        $this->assertSame('cancelled', $booking->fresh()->status);
        $this->assertSame('open', $slot->fresh()->status);
        $this->assertSame(2, (int) $sub->fresh()->credits_remaining);
    }
}
