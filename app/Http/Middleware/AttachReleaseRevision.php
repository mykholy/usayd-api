<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class AttachReleaseRevision
{
    public const HEADER = 'X-Usayd-Revision';

    /** @var array<string, string|null> */
    private static array $gitCache = [];

    public function handle(Request $request, Closure $next): Response
    {
        /** @var Response $response */
        $response = $next($request);

        $revision = $this->resolveRevision();
        if ($revision !== null) {
            $response->headers->set(self::HEADER, $revision);
        }

        return $response;
    }

    public function resolveRevision(?string $basePath = null): ?string
    {
        $configured = config('app.revision');

        if ($configured !== null && $configured !== '') {
            return self::isValidSha($configured) ? $configured : null;
        }

        return self::resolveFromGit($basePath ?? base_path());
    }

    public static function resolveFromGit(string $basePath): ?string
    {
        if (array_key_exists($basePath, self::$gitCache)) {
            return self::$gitCache[$basePath];
        }

        $sha = self::readGitHeadSha($basePath);
        self::$gitCache[$basePath] = $sha;

        return $sha;
    }

    public static function resetCache(): void
    {
        self::$gitCache = [];
    }

    private static function isValidSha(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[0-9a-f]{40}\z/', $value) === 1;
    }

    private static function readGitHeadSha(string $basePath): ?string
    {
        $gitDir = rtrim($basePath, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'.git';
        $headPath = $gitDir.DIRECTORY_SEPARATOR.'HEAD';

        if (! @is_file($headPath) || ! @is_readable($headPath)) {
            return null;
        }

        $head = @file_get_contents($headPath);
        if (! is_string($head)) {
            return null;
        }

        $head = trim($head);
        if (self::isValidSha($head)) {
            return $head;
        }

        if (! str_starts_with($head, 'ref: ')) {
            return null;
        }

        $ref = trim(substr($head, 5));
        if (preg_match('#^refs/[A-Za-z0-9._/+@-]+\z#', $ref) !== 1 || str_contains($ref, '..')) {
            return null;
        }

        $refPath = $gitDir.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $ref);
        if (@is_file($refPath) && @is_readable($refPath)) {
            $refSha = @file_get_contents($refPath);
            if (is_string($refSha)) {
                $candidate = trim($refSha);
                if (self::isValidSha($candidate)) {
                    return $candidate;
                }
            }
        }

        return self::readPackedRefSha($gitDir, $ref);
    }

    private static function readPackedRefSha(string $gitDir, string $ref): ?string
    {
        $packedRefsPath = $gitDir.DIRECTORY_SEPARATOR.'packed-refs';
        if (! @is_file($packedRefsPath) || ! @is_readable($packedRefsPath)) {
            return null;
        }

        $contents = @file_get_contents($packedRefsPath);
        if (! is_string($contents)) {
            return null;
        }

        foreach (preg_split('/\R/', $contents) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#') || str_starts_with($line, '^')) {
                continue;
            }

            $parts = explode(' ', $line, 2);
            if (count($parts) === 2 && $parts[1] === $ref && self::isValidSha($parts[0])) {
                return $parts[0];
            }
        }

        return null;
    }
}
