<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\UserRole;
use App\Models\AuditEvent;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

final class EnsureStagingAdminCommand extends Command
{
    protected $signature = 'usayd:ensure-staging-admin
        {--email=admin@usayd-staging.local : Admin account email address}
        {--name=Usayd Staging Admin : Admin display name}
        {--password= : Optional explicit password (otherwise CSPRNG generated)}
        {--locale=ar : Preferred locale (ar or en)}';

    protected $description = 'Provision or update a staging administrator account (strictly forbidden in production).';

    public function handle(): int
    {
        if (app()->environment('production')) {
            $this->error('Refusing to run usayd:ensure-staging-admin in production environment.');

            return self::FAILURE;
        }

        $email = strtolower(trim((string) $this->option('email')));
        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $this->error('Provide a valid --email address.');

            return self::FAILURE;
        }

        $locale = strtolower(trim((string) $this->option('locale')));
        if (! in_array($locale, ['ar', 'en'], true)) {
            $locale = 'ar';
        }

        $explicitPassword = (string) $this->option('password');
        $password = $explicitPassword !== '' ? $explicitPassword : Str::password(20, true, true, true, false);
        if (strlen($password) < 12) {
            $this->error('Password must be at least 12 characters.');

            return self::FAILURE;
        }

        $user = User::query()->updateOrCreate(
            ['email' => $email],
            [
                'name' => trim((string) $this->option('name')) ?: 'Usayd Staging Admin',
                'password' => Hash::make($password),
                'role' => UserRole::ADMIN->value,
                'status' => 'active',
                'locale' => $locale,
                'timezone_id' => 'Africa/Cairo',
                'email_verified_at' => now()->utc(),
            ],
        );

        AuditEvent::query()->create([
            'actor_id' => $user->id,
            'subject_type' => 'user',
            'subject_id' => (string) $user->id,
            'action' => 'system.staging_admin.ensured',
            'purpose' => 'Non-production staging admin provisioning',
            'metadata' => ['environment' => app()->environment(), 'locale' => $locale],
        ]);

        $this->info('Staging admin account ensured:');
        $this->line("  Email: {$user->email}");
        $roleLabel = $user->role instanceof UserRole ? $user->role->value : (string) $user->role;
        $this->line("  Role:  {$roleLabel}");
        if ($explicitPassword === '') {
            $this->line("  Password (one-time output): {$password}");
        } else {
            $this->line('  Password: [set from --password option]');
        }
        $this->line('  Next step: enable STAGING_LOGIN_ENABLED=true on the staging Web app and sign in at /login.');

        return self::SUCCESS;
    }
}
