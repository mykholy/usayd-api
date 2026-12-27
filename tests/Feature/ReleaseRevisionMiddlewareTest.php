<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Middleware\AttachReleaseRevision;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

final class ReleaseRevisionMiddlewareTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        AttachReleaseRevision::resetCache();
    }

    protected function tearDown(): void
    {
        AttachReleaseRevision::resetCache();
        parent::tearDown();
    }

    public function test_emits_header_for_valid_configured_lowercase_sha(): void
    {
        $sha = str_repeat('a1b2c3d4', 5);
        config(['app.revision' => $sha]);

        $response = $this->getJson('/api/v1/public/timezones');

        $response->assertOk();
        $response->assertHeader(AttachReleaseRevision::HEADER, $sha);
    }

    public function test_omits_header_for_invalid_configured_revisions(): void
    {
        $invalidValues = [
            'main',
            'abc1234',
            strtoupper(str_repeat('a1b2c3d4', 5)),
            str_repeat('a', 39),
            str_repeat('a', 41),
            '/etc/passwd',
            "deadbeef\nX-Injected: true",
        ];

        foreach ($invalidValues as $invalid) {
            config(['app.revision' => $invalid]);

            $response = $this->getJson('/api/v1/public/timezones');

            $response->assertOk();
            $this->assertFalse(
                $response->headers->has(AttachReleaseRevision::HEADER),
                'Expected header omitted for invalid revision value: '.$invalid,
            );
        }
    }

    public function test_resolves_git_head_detached_ref_packed_ref_and_missing(): void
    {
        $tmpDir = sys_get_temp_dir().'/usayd_rev_test_'.bin2hex(random_bytes(6));
        File::makeDirectory($tmpDir.'/.git/refs/heads', 0755, true);

        try {
            $sha1 = str_repeat('1234abcd', 5);
            $sha2 = str_repeat('5678ef01', 5);
            $sha3 = str_repeat('90abcdef', 5);

            // Detached HEAD
            File::put($tmpDir.'/.git/HEAD', $sha1."\n");
            $this->assertSame($sha1, AttachReleaseRevision::resolveFromGit($tmpDir));

            // Symbolic ref file
            AttachReleaseRevision::resetCache();
            File::put($tmpDir.'/.git/HEAD', "ref: refs/heads/main\n");
            File::put($tmpDir.'/.git/refs/heads/main', $sha2."\n");
            $this->assertSame($sha2, AttachReleaseRevision::resolveFromGit($tmpDir));

            // Packed ref fallback
            AttachReleaseRevision::resetCache();
            File::delete($tmpDir.'/.git/refs/heads/main');
            File::put($tmpDir.'/.git/packed-refs', "# pack-refs with: peeled\n{$sha3} refs/heads/main\n");
            $this->assertSame($sha3, AttachReleaseRevision::resolveFromGit($tmpDir));

            // Traversal ref rejected
            AttachReleaseRevision::resetCache();
            File::put($tmpDir.'/.git/HEAD', "ref: refs/../../secret\n");
            $this->assertNull(AttachReleaseRevision::resolveFromGit($tmpDir));

            // Missing .git directory
            $emptyDir = $tmpDir.'/no_git';
            File::makeDirectory($emptyDir, 0755, true);
            $this->assertNull(AttachReleaseRevision::resolveFromGit($emptyDir));
        } finally {
            File::deleteDirectory($tmpDir);
        }
    }

    public function test_git_fallback_used_only_when_config_missing_and_strict_validation(): void
    {
        $sha = str_repeat('c', 40);
        $tmp = sys_get_temp_dir().'/usayd_rev_'.bin2hex(random_bytes(4));
        File::makeDirectory($tmp.'/.git/refs/heads', 0755, true);

        try {
            File::put($tmp.'/.git/HEAD', "ref: refs/heads/release+pilot\n");
            File::put($tmp.'/.git/refs/heads/release+pilot', $sha."\n");
            AttachReleaseRevision::resetCache();

            config(['app.revision' => null]);
            $mw = new AttachReleaseRevision;
            $this->assertSame($sha, $mw->resolveRevision($tmp));

            config(['app.revision' => $sha]);
            $this->assertSame($sha, $mw->resolveRevision($tmp));

            config(['app.revision' => $sha."\n"]);
            $this->assertNull($mw->resolveRevision($tmp));
        } finally {
            AttachReleaseRevision::resetCache();
            File::deleteDirectory($tmp);
        }
    }
}
