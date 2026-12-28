<?php

declare(strict_types=1);

namespace App\Modules\Identity\Infrastructure\Authentication;

use App\Modules\Identity\Application\Ports\LoginAttempts;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

final class LaravelLoginAttempts implements LoginAttempts
{
    private const MAX_ATTEMPTS_PER_ACCOUNT = 5;

    private const MAX_ATTEMPTS_PER_IP = 20;

    private const DECAY_SECONDS = 60;

    public function retryAfter(string $email, string $ip): ?int
    {
        $accountKey = $this->key($email, $ip);
        $ipKey = $this->ipKey($ip);

        $accountThrottled = RateLimiter::tooManyAttempts($accountKey, self::MAX_ATTEMPTS_PER_ACCOUNT);
        $ipThrottled = $ip !== '' && RateLimiter::tooManyAttempts($ipKey, self::MAX_ATTEMPTS_PER_IP);

        if (! $accountThrottled && ! $ipThrottled) {
            return null;
        }

        $wait = 0;
        if ($accountThrottled) {
            $wait = max($wait, RateLimiter::availableIn($accountKey));
        }
        if ($ipThrottled) {
            $wait = max($wait, RateLimiter::availableIn($ipKey));
        }

        return max(1, $wait);
    }

    public function fail(string $email, string $ip): void
    {
        RateLimiter::hit($this->key($email, $ip), self::DECAY_SECONDS);
        if ($ip !== '') {
            RateLimiter::hit($this->ipKey($ip), self::DECAY_SECONDS);
        }
    }

    public function clear(string $email, string $ip): void
    {
        RateLimiter::clear($this->key($email, $ip));
    }

    private function key(string $email, string $ip): string
    {
        return 'login:'.Str::lower(trim($email)).'|'.$ip;
    }

    private function ipKey(string $ip): string
    {
        return 'login:ip:'.$ip;
    }
}
