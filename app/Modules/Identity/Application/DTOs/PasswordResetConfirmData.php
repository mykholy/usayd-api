<?php

declare(strict_types=1);

namespace App\Modules\Identity\Application\DTOs;

final readonly class PasswordResetConfirmData
{
    public function __construct(
        public string $email,
        #[\SensitiveParameter] public string $token,
        #[\SensitiveParameter] public string $password,
        public string $ip,
    ) {}
}
