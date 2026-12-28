<?php

declare(strict_types=1);

namespace Tests\Unit\Identity;

use App\Modules\Identity\Domain\AgeBand;
use App\Modules\Identity\Domain\RegistrationEligibilityPolicy;
use PHPUnit\Framework\TestCase;

final class RegistrationEligibilityPolicyTest extends TestCase
{
    public function test_minors_are_denied_when_minors_flag_is_disabled(): void
    {
        $policy = new RegistrationEligibilityPolicy;

        $this->assertFalse($policy->canRegister(AgeBand::MINOR_UNDER_13, false));
        $this->assertFalse($policy->canRegister(AgeBand::MINOR_13_17, false));
        $this->assertTrue($policy->canRegister(AgeBand::ADULT, false));
    }

    public function test_minors_are_allowed_only_when_explicitly_enabled(): void
    {
        $policy = new RegistrationEligibilityPolicy;

        $this->assertTrue($policy->canRegister(AgeBand::MINOR_UNDER_13, true));
        $this->assertTrue($policy->canRegister(AgeBand::MINOR_13_17, true));
        $this->assertTrue($policy->canRegister(AgeBand::ADULT, true));
    }

    public function test_protected_minor_age_band_cannot_change_without_verified_evidence(): void
    {
        $policy = new RegistrationEligibilityPolicy;

        $this->assertTrue($policy->canChangeAgeBand(AgeBand::MINOR_UNDER_13, AgeBand::MINOR_UNDER_13, false));
        $this->assertFalse($policy->canChangeAgeBand(AgeBand::MINOR_UNDER_13, AgeBand::ADULT, false));
        $this->assertFalse($policy->canChangeAgeBand(AgeBand::MINOR_13_17, AgeBand::ADULT, false));
        $this->assertFalse($policy->canChangeAgeBand(AgeBand::MINOR_UNDER_13, AgeBand::MINOR_13_17, false));

        $this->assertTrue($policy->canChangeAgeBand(AgeBand::MINOR_UNDER_13, AgeBand::ADULT, true));
        $this->assertTrue($policy->canChangeAgeBand(AgeBand::MINOR_13_17, AgeBand::ADULT, true));
        $this->assertTrue($policy->canChangeAgeBand(AgeBand::ADULT, AgeBand::MINOR_13_17, false));
    }

    public function test_country_code_normalization_accepts_only_iso_alpha_2(): void
    {
        $policy = new RegistrationEligibilityPolicy;

        $this->assertSame('EG', $policy->normalizeCountryCode(' eg '));
        $this->assertSame('SA', $policy->normalizeCountryCode('SA'));
        $this->assertNull($policy->normalizeCountryCode(null));
        $this->assertNull($policy->normalizeCountryCode(''));
        $this->assertNull($policy->normalizeCountryCode('EGY'));
        $this->assertNull($policy->normalizeCountryCode('E1'));
        $this->assertNull($policy->normalizeCountryCode('12'));
    }
}
