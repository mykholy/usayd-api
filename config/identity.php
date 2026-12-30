<?php

return [
    'registration_country' => env('IDENTITY_REGISTRATION_COUNTRY', 'EG'),
    'registration_timezone' => env('IDENTITY_REGISTRATION_TIMEZONE', 'Africa/Cairo'),
    'password_reset_ttl_minutes' => (int) env('IDENTITY_PASSWORD_RESET_TTL_MINUTES', 30),
];
