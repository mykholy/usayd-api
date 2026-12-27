<?php

declare(strict_types=1);

namespace App\Modules\Booking\Application\DTOs;

use App\Modules\Booking\Domain\SlotInterval;
use InvalidArgumentException;

final readonly class AvailableSlot
{
    public function __construct(
        public string $id,
        public string $teacherId,
        public string $programId,
        public SlotInterval $interval,
    ) {
        if (trim($id) === '' || trim($teacherId) === '' || trim($programId) === '') {
            throw new InvalidArgumentException('invalid_slot_projection');
        }
    }
}
