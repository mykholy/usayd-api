<?php

declare(strict_types=1);

namespace App\Modules\Identity\Domain;

/**
 * Pure domain eligibility invariants for FR-IAM-002 (USYD-121).
 * Keeps minors fail-closed while feature_paid_learning_minors is disabled
 * and prevents changing a protected minor age band without verification.
 */
final class RegistrationEligibilityPolicy
{
    public function canRegister(AgeBand $ageBand, bool $minorsEnabled): bool
    {
        if ($ageBand->isMinor() && ! $minorsEnabled) {
            return false;
        }

        return true;
    }

    public function canChangeAgeBand(AgeBand $current, AgeBand $requested, bool $hasVerifiedEvidence): bool
    {
        if ($current === $requested) {
            return true;
        }

        if ($current->isMinor()) {
            return $hasVerifiedEvidence;
        }

        return true;
    }

    public function normalizeCountryCode(?string $country): ?string
    {
        if ($country === null) {
            return null;
        }

        $normalized = strtoupper(trim($country));

        return preg_match('/^[A-Z]{2}$/D', $normalized) === 1 ? $normalized : null;
    }
}
