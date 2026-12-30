<?php

declare(strict_types=1);

namespace App\Modules\Identity\Infrastructure\Providers;

use App\Modules\Identity\Application\Ports\AccountStore;
use App\Modules\Identity\Application\Ports\AuthenticationAudit;
use App\Modules\Identity\Application\Ports\IdentityTransaction;
use App\Modules\Identity\Application\Ports\LoginAttempts;
use App\Modules\Identity\Application\Ports\PasswordResetNotifier;
use App\Modules\Identity\Application\Ports\PasswordResetStore;
use App\Modules\Identity\Application\Ports\RegionalPreferenceStore;
use App\Modules\Identity\Application\Ports\SessionAuthenticator;
use App\Modules\Identity\Application\Ports\TokenManager;
use App\Modules\Identity\Infrastructure\Audit\EloquentAuthenticationAudit;
use App\Modules\Identity\Infrastructure\Authentication\LaravelLoginAttempts;
use App\Modules\Identity\Infrastructure\Authentication\LaravelSessionAuthenticator;
use App\Modules\Identity\Infrastructure\Authentication\SanctumTokenManager;
use App\Modules\Identity\Infrastructure\Notifications\NullPasswordResetNotifier;
use App\Modules\Identity\Infrastructure\Persistence\DatabaseIdentityTransaction;
use App\Modules\Identity\Infrastructure\Persistence\EloquentAccountStore;
use App\Modules\Identity\Infrastructure\Persistence\EloquentPasswordResetStore;
use App\Modules\Identity\Infrastructure\Persistence\EloquentRegionalPreferenceStore;
use Illuminate\Cache\RateLimiter as CacheRateLimiter;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

final class IdentityServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(AccountStore::class, EloquentAccountStore::class);
        $this->app->bind(PasswordResetStore::class, EloquentPasswordResetStore::class);
        $this->app->bind(PasswordResetNotifier::class, NullPasswordResetNotifier::class);
        $this->app->bind(RegionalPreferenceStore::class, EloquentRegionalPreferenceStore::class);
        $this->app->bind(IdentityTransaction::class, DatabaseIdentityTransaction::class);
        $this->app->bind(AuthenticationAudit::class, EloquentAuthenticationAudit::class);
        $this->app->bind(LoginAttempts::class, LaravelLoginAttempts::class);
        $this->app->bind(SessionAuthenticator::class, LaravelSessionAuthenticator::class);
        $this->app->bind(TokenManager::class, SanctumTokenManager::class);
    }

    public function boot(): void
    {
        $this->app->resolving(CacheRateLimiter::class, static function (CacheRateLimiter $limiter): void {
            $limiter->for('auth-register', static fn (Request $request): Limit => Limit::perMinute(10)->by((string) $request->ip()));
            $limiter->for('auth-refresh', static fn (Request $request): Limit => Limit::perMinute(30)->by((string) $request->ip()));
            $limiter->for('auth-password-forgot', static function (Request $request): array {
                $email = is_string($request->input('email')) ? Str::lower(trim($request->input('email'))) : '';

                return [
                    Limit::perMinute(5)->by('forgot:ip:'.(string) $request->ip()),
                    Limit::perMinute(3)->by('forgot:email:'.hash('sha256', $email)),
                ];
            });
            $limiter->for('auth-password-reset', static fn (Request $request): Limit => Limit::perMinute(10)->by('reset:ip:'.(string) $request->ip()));
        });
    }
}
