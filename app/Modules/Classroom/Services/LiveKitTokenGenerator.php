<?php

declare(strict_types=1);

namespace App\Modules\Classroom\Services;

final class LiveKitTokenGenerator
{
    public function isConfigured(): bool
    {
        return trim((string) config('livekit.api_key', '')) !== ''
            && trim((string) config('livekit.api_secret', '')) !== '';
    }

    /**
     * Mint a pure-PHP HS256 LiveKit access token with recording unconditionally disabled.
     *
     * @return array{url: string, room: string, token: string, role: string, recording_enabled: bool}|null
     */
    public function createJoinPayload(int $bookingId, int $userId, string $role): ?array
    {
        $apiKey = trim((string) config('livekit.api_key', ''));
        $apiSecret = trim((string) config('livekit.api_secret', ''));
        if ($apiKey === '' || $apiSecret === '') {
            return null;
        }

        $ttl = max(60, min(14400, (int) config('livekit.token_ttl_seconds', 3600)));
        $now = time();
        $room = "usayd-lesson-{$bookingId}";

        $header = $this->base64UrlEncode((string) json_encode(['alg' => 'HS256', 'typ' => 'JWT'], JSON_THROW_ON_ERROR));
        $claims = $this->base64UrlEncode((string) json_encode([
            'iss' => $apiKey,
            'sub' => (string) $userId,
            'nbf' => $now - 5,
            'exp' => $now + $ttl,
            'metadata' => (string) json_encode(['role' => $role], JSON_THROW_ON_ERROR),
            'video' => [
                'roomJoin' => true,
                'room' => $room,
                'canPublish' => true,
                'canSubscribe' => true,
                'canPublishData' => true,
                'roomRecord' => false,
            ],
        ], JSON_THROW_ON_ERROR));

        $signature = $this->base64UrlEncode(hash_hmac('sha256', "{$header}.{$claims}", $apiSecret, true));

        return [
            'url' => (string) config('livekit.url', ''),
            'room' => $room,
            'token' => "{$header}.{$claims}.{$signature}",
            'role' => $role,
            'recording_enabled' => false,
        ];
    }

    private function base64UrlEncode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
