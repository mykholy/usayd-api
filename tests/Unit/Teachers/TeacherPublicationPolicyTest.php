<?php

declare(strict_types=1);

namespace Tests\Unit\Teachers;

use App\Modules\Teachers\Domain\TeacherPublicationPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TeacherPublicationPolicyTest extends TestCase
{
    #[DataProvider('publicationCases')]
    public function test_publication_requires_every_authoritative_gate(
        string $employment,
        string $qualification,
        bool $published,
        bool $consent,
        bool $market,
        bool $expected,
    ): void {
        self::assertSame($expected, (new TeacherPublicationPolicy)->permits(
            $employment,
            $qualification,
            $published,
            $consent,
            $market,
        ));
    }

    public static function publicationCases(): array
    {
        return [
            'eligible' => ['active', 'verified', true, true, true, true],
            'candidate' => ['candidate', 'verified', true, true, true, false],
            'approved not active' => ['approved', 'verified', true, true, true, false],
            'suspended' => ['suspended', 'verified', true, true, true, false],
            'offboarded' => ['offboarded', 'verified', true, true, true, false],
            'unknown employment' => ['unknown', 'verified', true, true, true, false],
            'pending qualification' => ['active', 'pending', true, true, true, false],
            'revoked qualification' => ['active', 'revoked', true, true, true, false],
            'unknown qualification' => ['active', 'unknown', true, true, true, false],
            'unpublished' => ['active', 'verified', false, true, true, false],
            'consent missing or withdrawn' => ['active', 'verified', true, false, true, false],
            'outside market' => ['active', 'verified', true, true, false, false],
        ];
    }
}
