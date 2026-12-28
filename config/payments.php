<?php

declare(strict_types=1);

return [
    // Live paid charging remains disabled until commercial/legal owner approval (USYD-812).
    'sandbox_enabled' => (bool) env('PAYMENTS_SANDBOX_ENABLED', false),
    'default_provider' => (string) env('PAYMENTS_DEFAULT_PROVIDER', 'sandbox'),
    'webhook_secret' => (string) env('PAYMENTS_WEBHOOK_SECRET', ''),
    'webhook_tolerance_seconds' => (int) env('PAYMENTS_WEBHOOK_TOLERANCE_SECONDS', 300),
    'webhook_require_timestamp' => (bool) env('PAYMENTS_WEBHOOK_REQUIRE_TIMESTAMP', false),
];
