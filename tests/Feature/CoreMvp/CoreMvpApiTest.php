<?php

declare(strict_types=1);

namespace Tests\Feature\CoreMvp;

use App\Models\User;
use App\Modules\Booking\Infrastructure\Models\AvailabilitySlot;
use App\Modules\Booking\Infrastructure\Models\Booking;
use App\Modules\Catalog\Infrastructure\Models\Market;
use App\Modules\Catalog\Infrastructure\Models\PricingPlan;
use App\Modules\Catalog\Infrastructure\Models\Program;
use App\Modules\Payments\Domain\SubscriptionState;
use App\Modules\Payments\Infrastructure\Models\Subscription;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class CoreMvpApiTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, string> */
    private array $tokens = [];

    private function api(User $user, string $method, string $uri, array $data = [], ?string $idemKey = null): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $token = $this->tokens[$user->id] ??= $user->createToken('test', ['access-api'])->plainTextToken;
        $headers = ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];
        if ($idemKey !== null) {
            $headers['Idempotency-Key'] = $idemKey;
        }

        return $this->json($method, $uri, $data, $headers);
    }

    public function test_all_eight_routes_require_authentication(): void
    {
        foreach ([
            ['GET', '/api/v1/booking/available-slots?from=2026-12-28T00:00:00Z&to=2026-12-29T00:00:00Z'],
            ['GET', '/api/v1/bookings'],
            ['POST', '/api/v1/bookings'],
            ['POST', '/api/v1/lessons/1/join'],
            ['GET', '/api/v1/lessons/1/report'],
            ['POST', '/api/v1/lessons/1/report'],
            ['GET', '/api/v1/subscriptions'],
            ['POST', '/api/v1/me/checkout-quotes'],
        ] as [$method, $uri]) {
            $this->json($method, $uri)->assertUnauthorized();
        }
    }

    public function test_booking_flow_idempotency_conflict_and_isolation(): void
    {
        $l1 = User::factory()->create(['role' => 'learner', 'status' => 'active']);
        $l2 = User::factory()->create(['role' => 'learner', 'status' => 'active']);
        $t1 = User::factory()->create(['role' => 'teacher', 'status' => 'active']);
        $t2 = User::factory()->create(['role' => 'teacher', 'status' => 'active']);
        $prog = Program::query()->create(['slug' => 'p1', 'title_ar' => 'ب', 'title_en' => 'P', 'summary_ar' => 'س', 'summary_en' => 'S', 'description_ar' => 'د', 'description_en' => 'D', 'level' => 'beginner', 'audience' => 'adult', 'duration_minutes' => 45, 'is_published' => true]);
        $start = now()->utc()->addHours(3)->startOfHour();
        $slot = AvailabilitySlot::query()->create(['teacher_id' => $t1->id, 'program_id' => $prog->id, 'starts_at' => $start, 'ends_at' => $start->copy()->addMinutes(45), 'status' => 'open']);
        $sub = Subscription::query()->create(['learner_id' => $l1->id, 'program_id' => $prog->id, 'plan_code' => 'eg-8', 'status' => SubscriptionState::Active->value, 'credits_remaining' => 2, 'currency_code' => 'EGP']);

        $from = urlencode(now()->utc()->addHour()->toIso8601String());
        $to = urlencode(now()->utc()->addDays(2)->toIso8601String());
        $this->api($l1, 'GET', "/api/v1/booking/available-slots?from={$from}&to={$to}&program_id={$prog->id}&teacher_id={$t1->id}")
            ->assertOk()->assertJsonPath('data.0.id', $slot->id);

        $body = ['slot_id' => $slot->id, 'subscription_id' => $sub->id];
        $res = $this->api($l1, 'POST', '/api/v1/bookings', $body, 'book-key-001')
            ->assertCreated()->assertJsonPath('data.status', 'confirmed');
        $bookingId = $res->json('data.id');
        $this->assertSame(1, $sub->fresh()->credits_remaining);

        // Idempotent replay returns same booking without double-decrement
        $this->api($l1, 'POST', '/api/v1/bookings', $body, 'book-key-001')
            ->assertCreated()->assertJsonPath('data.id', $bookingId)->assertHeader('Idempotent-Replayed', 'true');
        $this->assertSame(1, $sub->fresh()->credits_remaining);

        // Changed body with same key -> 422
        $this->api($l1, 'POST', '/api/v1/bookings', ['slot_id' => $slot->id], 'book-key-001')->assertUnprocessable();

        // Double-booking by second learner -> 409
        $this->api($l2, 'POST', '/api/v1/bookings', ['slot_id' => $slot->id])->assertConflict();

        // Isolation across learners and teachers
        $this->api($l1, 'GET', '/api/v1/bookings')->assertOk()->assertJsonPath('meta.total', 1);
        $this->api($l2, 'GET', '/api/v1/bookings')->assertOk()->assertJsonPath('meta.total', 0);
        $this->api($t1, 'GET', '/api/v1/bookings')->assertOk()->assertJsonPath('meta.total', 1);
        $this->api($t2, 'GET', '/api/v1/bookings')->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_join_window_and_report_privacy_across_roles(): void
    {
        $l1 = User::factory()->create(['role' => 'learner', 'status' => 'active']);
        $l2 = User::factory()->create(['role' => 'learner', 'status' => 'active']);
        $t1 = User::factory()->create(['role' => 'teacher', 'status' => 'active']);
        $t2 = User::factory()->create(['role' => 'teacher', 'status' => 'active']);
        $sOpen = AvailabilitySlot::query()->create(['teacher_id' => $t1->id, 'starts_at' => now()->utc()->subMinutes(5), 'ends_at' => now()->utc()->addMinutes(40), 'status' => 'reserved']);
        $sFuture = AvailabilitySlot::query()->create(['teacher_id' => $t1->id, 'starts_at' => now()->utc()->addHours(5), 'ends_at' => now()->utc()->addHours(6), 'status' => 'reserved']);
        $open = Booking::query()->create(['learner_id' => $l1->id, 'teacher_id' => $t1->id, 'slot_id' => $sOpen->id, 'starts_at' => $sOpen->starts_at, 'ends_at' => $sOpen->ends_at, 'status' => 'confirmed', 'meeting_url' => 'https://meet.example/room']);
        $future = Booking::query()->create(['learner_id' => $l1->id, 'teacher_id' => $t1->id, 'slot_id' => $sFuture->id, 'starts_at' => $sFuture->starts_at, 'ends_at' => $sFuture->ends_at, 'status' => 'confirmed']);

        $this->api($l1, 'POST', "/api/v1/lessons/{$open->id}/join")->assertOk()->assertJsonPath('data.can_join', true);
        $this->api($t1, 'POST', "/api/v1/lessons/{$open->id}/join")->assertOk()->assertJsonPath('data.window_status', 'open');
        $this->api($l2, 'POST', "/api/v1/lessons/{$open->id}/join")->assertForbidden();
        $this->api($l1, 'POST', "/api/v1/lessons/{$future->id}/join")->assertConflict();

        $draft = ['summary' => 'Good Tajweed', 'attendance_status' => 'present', 'status' => 'draft'];
        $this->api($t2, 'POST', "/api/v1/lessons/{$open->id}/report", $draft)->assertForbidden();
        $this->api($l1, 'POST', "/api/v1/lessons/{$open->id}/report", $draft)->assertForbidden();
        $this->api($t1, 'POST', "/api/v1/lessons/{$open->id}/report", $draft)->assertCreated()->assertJsonPath('data.status', 'draft');

        $this->api($t1, 'GET', "/api/v1/lessons/{$open->id}/report")->assertOk()->assertJsonPath('data.status', 'draft');
        $this->api($l1, 'GET', "/api/v1/lessons/{$open->id}/report")->assertNotFound();

        $this->api($t1, 'POST', "/api/v1/lessons/{$open->id}/report", ['summary' => 'Final report', 'attendance_status' => 'present', 'status' => 'published'])->assertOk()->assertJsonPath('data.status', 'published');
        $this->api($l1, 'GET', "/api/v1/lessons/{$open->id}/report")->assertOk()->assertJsonPath('data.summary', 'Final report');
        $this->api($l2, 'GET', "/api/v1/lessons/{$open->id}/report")->assertForbidden();
        $this->api($t1, 'POST', "/api/v1/lessons/{$open->id}/report", ['summary' => 'Overwrite', 'attendance_status' => 'present', 'status' => 'draft'])->assertConflict();
    }

    public function test_subscriptions_isolation_and_non_charging_checkout_quote(): void
    {
        $l1 = User::factory()->create(['role' => 'learner', 'status' => 'active']);
        $l2 = User::factory()->create(['role' => 'learner', 'status' => 'active']);
        Subscription::query()->create(['learner_id' => $l1->id, 'plan_code' => 'eg-8', 'status' => SubscriptionState::Active->value, 'credits_remaining' => 4, 'currency_code' => 'EGP']);
        Market::query()->create(['code' => 'EG', 'name_ar' => 'مصر', 'name_en' => 'Egypt', 'currency_code' => 'EGP', 'is_active' => true, 'default_timezone' => 'Africa/Cairo', 'waitlist_only' => true]);
        PricingPlan::query()->create(['market_code' => 'EG', 'code' => 'eg-8', 'name_ar' => 'خطة', 'name_en' => 'Plan', 'currency_code' => 'EGP', 'unit_amount_minor' => 100000, 'fraction_digits' => 2, 'lessons_per_month' => 8, 'billing_period' => 'monthly', 'is_active' => true]);

        $this->api($l1, 'GET', '/api/v1/subscriptions')->assertOk()->assertJsonPath('meta.total', 1);
        $this->api($l2, 'GET', '/api/v1/subscriptions')->assertOk()->assertJsonPath('meta.total', 0);

        $this->api($l1, 'POST', '/api/v1/me/checkout-quotes', ['plan_code' => 'eg-8', 'market_code' => 'EG'])
            ->assertOk()
            ->assertJsonPath('data.subtotal_minor', 100000)
            ->assertJsonPath('data.discount_minor', 0)
            ->assertJsonPath('data.tax_minor', 0)
            ->assertJsonPath('data.total_minor', 100000)
            ->assertJsonPath('data.checkout_enabled', false);

        $this->api($l1, 'POST', '/api/v1/me/checkout-quotes', ['plan_code' => 'eg-8', 'market_code' => 'EG', 'discount_minor' => 0, 'tax_minor' => 0])
            ->assertOk()
            ->assertJsonPath('data.total_minor', 100000)
            ->assertJsonPath('data.checkout_enabled', false);

        $this->api($l1, 'POST', '/api/v1/me/checkout-quotes', ['plan_code' => 'eg-8', 'market_code' => 'EG', 'discount_minor' => 15000])
            ->assertUnprocessable();
        $this->api($l1, 'POST', '/api/v1/me/checkout-quotes', ['plan_code' => 'eg-8', 'market_code' => 'EG', 'tax_minor' => 5000])
            ->assertUnprocessable();

        $this->api($l1, 'POST', '/api/v1/me/checkout-quotes', ['plan_code' => 'missing'])->assertNotFound();
        $this->api($l1, 'POST', '/api/v1/me/checkout-quotes', ['plan_code' => 'eg-8', 'discount_minor' => 999999])->assertUnprocessable();
    }
}
