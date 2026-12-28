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
     * @return array{provider: string, url: string, room: string, token: string, role: string, participant_identity: string, expires_at: string, recording_enabled: bool}|null
     */
    public function createJoinPayload(int $bookingId, int $userId, string $role): ?array
    {
        $apiKey = trim((string) config('livekit.api_key', ''));
        $apiSecret = trim((string) config('livekit.api_secret', ''));
        if ($apiKey === '' || $apiSecret === '') {
            return null;
        }

        // Enforce a short-lived TTL (60s..3600s); never mint indefinite tokens.
        $ttl = max(60, min(3600, (int) config('livekit.token_ttl_seconds', 1800)));
        $now = time();
        $expiresAt = $now + $ttl;
        $room = "usayd-lesson-{$bookingId}";
        $identity = (string) $userId;

        $header = $this->base64UrlEncode((string) json_encode(['alg' => 'HS256', 'typ' => 'JWT'], JSON_THROW_ON_ERROR));
        $claims = $this->base64UrlEncode((string) json_encode([
            'iss' => $apiKey,
            'sub' => $identity,
            'nbf' => $now - 5,
            'exp' => $expiresAt,
            'metadata' => (string) json_encode(['role' => $role], JSON_THROW_ON_ERROR),
            'video' => [
                'roomJoin' => true,
                'room' => $room,
                'canPublish' => true,
                'canSubscribe' => true,
                'canPublishData' => true,
                // Recording is unconditionally OFF until safeguarding/legal sign-off.
                'roomRecord' => false,
            ],
        ], JSON_THROW_ON_ERROR));

        $signature = $this->base64UrlEncode(hash_hmac('sha256', "{$header}.{$claims}", $apiSecret, true));

        return [
            'provider' => 'livekit',
            'url' => (string) config('livekit.url', ''),
            'room' => $room,
            'token' => "{$header}.{$claims}.{$signature}",
            'role' => $role,
            'participant_identity' => $identity,
            'expires_at' => gmdate('Y-m-d\TH:i:s\Z', $expiresAt),
            'recording_enabled' => false,
        ];
    }

    private function base64UrlEncode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
