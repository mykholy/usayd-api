<?php

declare(strict_types=1);

namespace App\Modules\Identity\Infrastructure\Notifications;

use App\Modules\Identity\Application\Ports\PasswordResetNotifier;

/**
 * Default fail-safe adapter until outbound email/SMTP provider credentials are authorized.
 * Intentionally never writes plaintext reset tokens to logs, audit events, or outbox payloads.
 */
final class NullPasswordResetNotifier implements PasswordResetNotifier
{
    public function sendResetLink(
        int $userId,
        string $email,
        string $locale,
        #[\SensitiveParameter] string $plainToken,
        string $expiresAt,
    ): void {}
}
