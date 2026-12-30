<?php

declare(strict_types=1);

namespace App\Modules\Identity\Application\Actions;

use App\Modules\Identity\Application\Ports\PasswordResetNotifier;
use App\Modules\Identity\Application\Ports\PasswordResetStore;
use Throwable;

final readonly class RequestPasswordResetAction
{
    public function __construct(
        private PasswordResetStore $resets,
        private PasswordResetNotifier $notifier,
    ) {}

    public function execute(string $email, int $ttlMinutes, string $ip): void
    {
        try {
            $issued = $this->resets->issueToken($email, $ttlMinutes, $ip);
            if ($issued !== null) {
                $this->notifier->sendResetLink($issued['user_id'], $issued['email'], $issued['locale'], $issued['plain_token'], $issued['expires_at']);
            }
        } catch (Throwable) {
            // Preserve identical 202 response on storage/outbox/delivery errors (no enumeration oracle).
        }
    }
}
