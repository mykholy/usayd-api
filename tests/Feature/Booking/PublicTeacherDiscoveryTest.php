<?php

declare(strict_types=1);

namespace Tests\Feature\Booking;

use App\Models\User;
use App\Modules\Booking\Infrastructure\Models\AvailabilitySlot;
use App\Modules\Booking\Infrastructure\Models\Booking;
use App\Modules\Catalog\Infrastructure\Models\Program;
use App\Modules\Teachers\Infrastructure\Models\TeacherProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class PublicTeacherDiscoveryTest extends TestCase
{
    use RefreshDatabase;

    private function makeProgram(string $slug = 'tchr-p'): Program
    {
        return Program::query()->create([
            'slug' => $slug,
            'title_ar' => 'برنامج',
            'title_en' => 'Program',
            'summary_ar' => 'ملخص',
            'summary_en' => 'Summary',
            'description_ar' => 'وصف',
            'description_en' => 'Description',
            'level' => 'beginner',
            'audience' => 'adult',
            'duration_minutes' => 45,
            'is_published' => true,
        ]);
    }

    public function test_public_teachers_directory_enforces_publication_policy_and_hides_pii(): void
    {
        $published = User::factory()->create(['role' => 'teacher', 'status' => 'active', 'email' => 'pub@example.test', 'phone' => '+201001112222']);
        TeacherProfile::query()->create([
            'user_id' => $published->id,
            'display_name_ar' => 'الشيخ أحمد',
            'display_name_en' => 'Sheikh Ahmad',
            'bio_ar' => 'نبذة تجريبية',
            'bio_en' => 'Sample bio',
            'languages' => ['ar', 'en'],
            'is_published' => true,
            'verified_at' => now()->utc()->subDay(),
        ]);

        $unpublished = User::factory()->create(['role' => 'teacher', 'status' => 'active']);
        TeacherProfile::query()->create([
            'user_id' => $unpublished->id,
            'display_name_ar' => 'غير منشور',
            'display_name_en' => 'Draft Teacher',
            'languages' => ['ar'],
            'is_published' => false,
            'verified_at' => now()->utc()->subDay(),
        ]);

        $unverified = User::factory()->create(['role' => 'teacher', 'status' => 'active']);
        TeacherProfile::query()->create([
            'user_id' => $unverified->id,
            'display_name_ar' => 'غير موثق',
            'display_name_en' => 'Unverified Teacher',
            'languages' => ['ar'],
            'is_published' => true,
            'verified_at' => null,
        ]);

        $suspended = User::factory()->create(['role' => 'teacher', 'status' => 'suspended']);
        TeacherProfile::query()->create([
            'user_id' => $suspended->id,
            'display_name_ar' => 'موقوف',
            'display_name_en' => 'Suspended Teacher',
            'languages' => ['ar'],
            'is_published' => true,
            'verified_at' => now()->utc()->subDay(),
        ]);

        // Unauthenticated public listing returns strictly the 1 published, verified, active teacher.
        $res = $this->getJson('/api/v1/teachers')->assertOk()->assertJsonPath('meta.total', 1);
        $row = $res->json('data.0');
        $this->assertSame($published->id, $row['id']);
        $this->assertTrue($row['is_verified']);
        $this->assertArrayNotHasKey('email', $row);
        $this->assertArrayNotHasKey('phone', $row);
        $this->assertArrayNotHasKey('verified_at', $row);

        // Language & search filters work and escape LIKE wildcards.
        $this->getJson('/api/v1/teachers?language=en')->assertOk()->assertJsonPath('meta.total', 1);
        $this->getJson('/api/v1/teachers?language=fr')->assertOk()->assertJsonPath('meta.total', 0);
        $this->getJson('/api/v1/teachers?q=Ahmad')->assertOk()->assertJsonPath('meta.total', 1);
        $this->getJson('/api/v1/teachers?q=%25')->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_teacher_availability_endpoint_requires_auth_and_published_verified_teacher(): void
    {
        $prog = $this->makeProgram();
        $learner = User::factory()->create(['role' => 'learner', 'status' => 'active']);
        $token = $learner->createToken('test', ['access-api'])->plainTextToken;
        $headers = ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];

        $published = User::factory()->create(['role' => 'teacher', 'status' => 'active']);
        TeacherProfile::query()->create([
            'user_id' => $published->id,
            'display_name_ar' => 'معلم',
            'display_name_en' => 'Teacher One',
            'languages' => ['ar'],
            'is_published' => true,
            'verified_at' => now()->utc()->subDay(),
        ]);

        $unpublished = User::factory()->create(['role' => 'teacher', 'status' => 'active']);
        TeacherProfile::query()->create([
            'user_id' => $unpublished->id,
            'display_name_ar' => 'مخفي',
            'display_name_en' => 'Hidden Teacher',
            'languages' => ['ar'],
            'is_published' => false,
            'verified_at' => now()->utc()->subDay(),
        ]);

        $base = now()->utc()->addDays(2)->startOfHour();
        $openSlot = AvailabilitySlot::query()->create([
            'teacher_id' => $published->id,
            'program_id' => $prog->id,
            'starts_at' => $base,
            'ends_at' => $base->copy()->addMinutes(45),
            'status' => 'open',
        ]);
        $staleSlot = AvailabilitySlot::query()->create([
            'teacher_id' => $published->id,
            'program_id' => $prog->id,
            'starts_at' => $base->copy()->addHours(2),
            'ends_at' => $base->copy()->addHours(2)->addMinutes(45),
            'status' => 'open',
        ]);
        Booking::query()->create([
            'learner_id' => $learner->id,
            'teacher_id' => $published->id,
            'slot_id' => $staleSlot->id,
            'program_id' => $prog->id,
            'starts_at' => $staleSlot->starts_at,
            'ends_at' => $staleSlot->ends_at,
            'status' => 'confirmed',
        ]);
        AvailabilitySlot::query()->create([
            'teacher_id' => $unpublished->id,
            'program_id' => $prog->id,
            'starts_at' => $base->copy()->addHours(4),
            'ends_at' => $base->copy()->addHours(4)->addMinutes(45),
            'status' => 'open',
        ]);

        // Unauthenticated -> 401
        $this->getJson("/api/v1/teachers/{$published->id}/availability")->assertUnauthorized();

        // Unpublished or malformed teacher ID -> 404
        $this->getJson("/api/v1/teachers/{$unpublished->id}/availability", $headers)->assertNotFound();
        $this->getJson('/api/v1/teachers/abc/availability', $headers)->assertNotFound();

        // Published teacher returns only the genuinely open slot (excludes stale booked slot) with local timezone
        $res = $this->getJson("/api/v1/teachers/{$published->id}/availability?timezone=Africa/Cairo", $headers)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $openSlot->id)
            ->assertJsonPath('data.0.display_timezone', 'Africa/Cairo');
        $this->assertStringEndsWith('+00:00', $res->json('data.0.starts_at'));
        $this->assertArrayHasKey('starts_at_local', $res->json('data.0'));

        // Range over 31 days rejected cleanly with 422
        $from = urlencode(now()->utc()->addHour()->toIso8601String());
        $to = urlencode(now()->utc()->addDays(40)->toIso8601String());
        $this->getJson("/api/v1/teachers/{$published->id}/availability?from={$from}&to={$to}", $headers)->assertUnprocessable();
    }
}
