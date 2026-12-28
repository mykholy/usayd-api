<?php

declare(strict_types=1);

namespace Tests\Feature\CoreMvp;

use App\Models\AuditEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class AdminAuditEventsTest extends TestCase
{
    use RefreshDatabase;

    private function asUser(User $user, string $uri): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $token = $user->createToken('test', ['access-api'])->plainTextToken;

        return $this->json('GET', $uri, [], ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json']);
    }

    public function test_admin_audit_events_enforces_rbac_and_filters(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $learner = User::factory()->create(['role' => 'learner', 'status' => 'active']);
        $teacher = User::factory()->create(['role' => 'teacher', 'status' => 'active']);

        AuditEvent::query()->create(['actor_id' => $admin->id, 'subject_type' => 'program', 'subject_id' => '1', 'action' => 'admin.program.created', 'purpose' => 'Test create']);
        AuditEvent::query()->create(['actor_id' => $admin->id, 'subject_type' => 'feature_flag', 'subject_id' => 'checkout_enabled', 'action' => 'feature_flag.updated', 'purpose' => 'Flag check']);

        $this->json('GET', '/api/v1/admin/audit-events')->assertUnauthorized();
        $this->asUser($learner, '/api/v1/admin/audit-events')->assertForbidden();
        $this->asUser($teacher, '/api/v1/admin/audit-events')->assertForbidden();

        $all = $this->asUser($admin, '/api/v1/admin/audit-events?per_page=10')->assertOk();
        $all->assertJsonPath('meta.total', 2)->assertJsonCount(2, 'data');

        $filtered = $this->asUser($admin, '/api/v1/admin/audit-events?action=feature_flag.updated')->assertOk();
        $filtered->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.subject_id', 'checkout_enabled');
    }
}
