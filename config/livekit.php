<?php

declare(strict_types=1);

return [
    // LiveKit production enablement remains gated on vendor/DPA approval (USYD-811) and VIDEO contract (USYD-93).
    'url' => (string) env('LIVEKIT_URL', ''),
    'api_key' => (string) env('LIVEKIT_API_KEY', ''),
    'api_secret' => (string) env('LIVEKIT_API_SECRET', ''),
    'token_ttl_seconds' => (int) env('LIVEKIT_TOKEN_TTL_SECONDS', 3600),
    // Recording is hard-disabled until safeguarding and legal approvals are recorded.
    'recording_enabled' => false,
];
