<?php

declare(strict_types=1);

namespace App\Modules\Teachers\Domain;

/**
 * Review candidate for FR-TCHR-002/005 and FR-GEO-004.
 * Inputs must be derived from authoritative server-side records, never request flags.
 */
final class TeacherPublicationPolicy
{
    public function permits(
        string $employmentState,
        string $qualificationStatus,
        bool $published,
        bool $publicationConsentCurrent,
        bool $marketEligible,
    ): bool {
        return $employmentState === 'active'
            && $qualificationStatus === 'verified'
            && $published
            && $publicationConsentCurrent
            && $marketEligible;
    }
}
