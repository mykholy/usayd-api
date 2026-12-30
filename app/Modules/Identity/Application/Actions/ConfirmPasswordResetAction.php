<?php

declare(strict_types=1);

namespace App\Modules\Identity\Application\Actions;

use App\Modules\Identity\Application\DTOs\PasswordResetConfirmData;
use App\Modules\Identity\Application\Ports\PasswordResetStore;
use App\Modules\Identity\Application\Ports\SessionAuthenticator;

final readonly class ConfirmPasswordResetAction
{
    public function __construct(
        private PasswordResetStore $resets,
        private SessionAuthenticator $sessions,
    ) {}

    public function execute(PasswordResetConfirmData $data, int $ttlMinutes): void
    {
        $userId = $this->resets->consumeAndReset(
            $data->email,
            $data->token,
            $data->password,
            $ttlMinutes,
            $data->ip,
        );

        $this->sessions->destroyAll($userId);
    }
}
