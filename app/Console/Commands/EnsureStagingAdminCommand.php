<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\UserRole;
use App\Models\AuditEvent;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Provision or update a staging administrator account without hardcoding secrets.
 * Strictly refuses to run when APP_ENV is production.
 */
class EnsureStagingAdminCommand extends Command
{
    protected $signature = 'usayd:ensure-staging-admin
        {--email= : Administrator email address (required)}
        {--name=Usayd Staging Admin : Administrator display name}
        {--password= : Explicit password (if omitted, a strong CSPRNG password is generated and printed once)}
        {--locale=ar : Default locale (ar or en)}';

    protected $description = 'Create or update a non-production staging administrator account with audit trail';

    public function handle(): int
    {
        if (app()->environment('production')) {
            $this->error('Refused: usayd:ensure-staging-admin cannot run in production.');

            return self::FAILURE;
        }

        $email = strtolower(trim((string) $this->option('email')));
        if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->error('A valid --email option is required.');

            return self::FAILURE;
        }

        $locale = strtolower(trim((string) $this->option('locale')));
        if (! in_array($locale, ['ar', 'en'], true)) {
            $locale = 'ar';
        }

        $explicitPassword = (string) $this->option('password');
        $password = $explicitPassword !== '' ? $explicitPassword : Str::password(20);
        $name = trim((string) $this->option('name')) ?: 'Usayd Staging Admin';

        $user = DB::transaction(function () use ($email, $name, $password, $locale): User {
            $user = User::query()->updateOrCreate(
                ['email' => $email],
                [
                    'name' => $name,
                    'password' => Hash::make($password),
                    'role' => UserRole::ADMIN->value,
                    'status' => 'active',
                    'locale' => $locale,
                    'timezone' => 'Africa/Cairo',
                ],
            );

            // email_verified_at is guarded against ordinary mass assignment on User.
            $user->email_verified_at = now()->utc();
            $user->save();

            AuditEvent::query()->create([
                'actor_id' => $user->id,
                'subject_type' => 'user',
                'subject_id' => (string) $user->id,
                'action' => 'system.staging_admin.ensured',
                'purpose' => 'Non-production staging admin provisioning',
                'metadata' => ['environment' => app()->environment(), 'locale' => $locale],
            ]);

            return $user;
        });

        $this->info('Staging admin account ensured:');
        $this->line("  Email: {$user->email}");
        $roleLabel = $user->role instanceof UserRole ? $user->role->value : (string) $user->role;
        $this->line("  Role:  {$roleLabel}");
        if ($explicitPassword === '') {
            $this->output->writeln("  Password (one-time output): {$password}", OutputInterface::OUTPUT_RAW);
        } else {
            $this->line('  Password: [set from --password option]');
        }
        $this->line('  Next step: enable STAGING_LOGIN_ENABLED=true on the staging Web app and sign in at /login.');

        return self::SUCCESS;
    }
}
