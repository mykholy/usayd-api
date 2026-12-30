<?php

declare(strict_types=1);

return [
    // Educational chat stays disabled in production until policy & specialist gates pass (USYD-757 / USYD-785).
    'enabled' => (bool) env('CHAT_ENABLED', false),
    // Minor messaging remains strictly disabled pending safeguarding & verified guardian consent (O-04 / USYD-809).
    'minors_enabled' => false,
    'edit_window_seconds' => (int) env('CHAT_EDIT_WINDOW_SECONDS', 900),
    'max_body_length' => (int) env('CHAT_MAX_BODY_LENGTH', 2000),
    'max_page_limit' => (int) env('CHAT_MAX_PAGE_LIMIT', 50),
];
