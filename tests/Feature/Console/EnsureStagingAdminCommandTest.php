<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Enums\UserRole;
use App\Models\AuditEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

final class EnsureStagingAdminCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_creates_staging_admin_and_records_audit_event(): void
    {
        $this->artisan('usayd:ensure-staging-admin', [
            '--email' => 'owner-qa@example.invalid',
            '--name' => 'Owner QA Admin',
            '--password' => 'StrongQaPass!2027',
            '--locale' => 'ar',
        ])->assertSuccessful();

        $user = User::query()->where('email', 'owner-qa@example.invalid')->firstOrFail();
        $this->assertSame(UserRole::ADMIN->value, $user->role instanceof UserRole ? $user->role->value : $user->role);
        $this->assertSame('active', $user->status);
        $this->assertSame('Africa/Cairo', $user->timezone);
        $this->assertNotNull($user->email_verified_at);
        $this->assertTrue(Hash::check('StrongQaPass!2027', $user->password));
        $this->assertTrue(AuditEvent::query()->where('action', 'system.staging_admin.ensured')->where('subject_id', (string) $user->id)->exists());
    }

    public function test_refuses_to_run_in_production_environment(): void
    {
        $this->app->detectEnvironment(fn () => 'production');

        $this->artisan('usayd:ensure-staging-admin', [
            '--email' => 'prod-attempt@example.invalid',
            '--password' => 'StrongQaPass!2027',
        ])->assertFailed();

        $this->assertDatabaseMissing('users', ['email' => 'prod-attempt@example.invalid']);
    }
}
