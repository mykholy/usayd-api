<?php

declare(strict_types=1);

namespace App\Modules\Identity\Application\Ports;

interface PasswordResetNotifier
{
    public function sendResetLink(
        int $userId,
        string $email,
        string $locale,
        #[\SensitiveParameter] string $plainToken,
        string $expiresAt,
    ): void;
}
