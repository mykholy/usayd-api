<?php

declare(strict_types=1);

namespace App\Modules\Identity\Application\Actions;

use App\Modules\Identity\Application\Ports\PasswordResetStore;

final readonly class RequestPasswordResetAction
{
    public function __construct(private PasswordResetStore $resets) {}

    public function execute(string $email, int $ttlMinutes, string $ip): void
    {
        // Always execute uniformly; never expose whether an account existed.
        $this->resets->issueToken($email, $ttlMinutes, $ip);
    }
}
