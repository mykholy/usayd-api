<?php

declare(strict_types=1);

namespace Tests\Feature\CoreMvp;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class AdminKpisTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_kpis_alias_enforces_rbac_validation_and_delegates_to_summary(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $learner = User::factory()->create(['role' => 'learner', 'status' => 'active']);
        $teacher = User::factory()->create(['role' => 'teacher', 'status' => 'active']);

        $this->getJson('/api/v1/admin/kpis')->assertUnauthorized();

        foreach ([$learner, $teacher] as $nonAdmin) {
            $this->app['auth']->forgetGuards();
            $tok = $nonAdmin->createToken('kpis-deny', ['access-api'])->plainTextToken;
            $this->withToken($tok)->getJson('/api/v1/admin/kpis')->assertForbidden();
        }

        $this->app['auth']->forgetGuards();
        $adminToken = $admin->createToken('kpis-admin', ['access-api'])->plainTextToken;

        $summary = $this->withToken($adminToken)->getJson('/api/v1/admin/summary')->assertOk()->json('data');
        $kpis = $this->withToken($adminToken)->getJson('/api/v1/admin/kpis?from=2026-12-01&to=2026-12-30&market_code=EG')
            ->assertOk()
            ->assertJsonPath('data.filters.scope', 'all')
            ->assertJsonPath('data.filters.market_code', 'EG')
            ->json('data');

        $this->assertSame($summary['users'], $kpis['users']);
        $this->assertSame($summary['bookings'], $kpis['bookings']);

        $scoped = $this->withToken($adminToken)->getJson('/api/v1/admin/kpis?scope=bookings')->assertOk()->json('data');
        $this->assertArrayHasKey('bookings', $scoped);
        $this->assertArrayNotHasKey('users', $scoped);

        $this->withToken($adminToken)->getJson('/api/v1/admin/kpis?scope=invalid')->assertUnprocessable();
        $this->withToken($adminToken)->getJson('/api/v1/admin/kpis?market_code=eg')->assertUnprocessable();
        $this->withToken($adminToken)->getJson('/api/v1/admin/kpis?from=2026-12-30&to=2026-12-01')->assertUnprocessable();
    }
}
