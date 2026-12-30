<?php

return [
    'UNAUTHORIZED' => [
        'title' => 'Unauthorized',
        'detail' => 'Authentication is required to access this resource.',
    ],
    'FORBIDDEN' => [
        'title' => 'Forbidden',
        'detail' => 'You do not have sufficient permissions to perform this action.',
    ],
    'RESOURCE_NOT_FOUND' => [
        'title' => 'Resource Not Found',
        'detail' => 'The requested resource was not found.',
    ],
    'CONFLICT' => [
        'title' => 'Conflict',
        'detail' => 'A state conflict occurred while processing the request.',
    ],
    'VALIDATION_FAILED' => [
        'title' => 'Validation Failed',
        'detail' => 'The provided input fields failed validation.',
    ],
    'RATE_LIMITED' => [
        'title' => 'Rate Limit Exceeded',
        'detail' => 'You have exceeded the allowed rate limit, please retry later.',
    ],
    'INTERNAL_ERROR' => [
        'title' => 'Internal Server Error',
        'detail' => 'An unexpected error occurred while processing your request. Please contact support with the trace ID.',
    ],
    'BAD_REQUEST' => [
        'title' => 'Bad Request',
        'detail' => 'The server cannot process the request due to an apparent client error.',
    ],
    'METHOD_NOT_ALLOWED' => [
        'title' => 'Method Not Allowed',
        'detail' => 'The HTTP method used is not supported for this route.',
    ],
    'SERVICE_UNAVAILABLE' => [
        'title' => 'Service Unavailable',
        'detail' => 'The service is temporarily unavailable. Please retry later.',
    ],
    'CSRF_TOKEN_MISMATCH' => [
        'title' => 'CSRF Token Mismatch',
        'detail' => 'The CSRF token is missing or expired. Please refresh your session and try again.',
    ],
    'GONE' => [
        'title' => 'Resource Gone',
        'detail' => 'The requested resource is no longer available or has expired.',
    ],
    'PASSWORD_RESET_TOKEN_INVALID' => [
        'title' => 'Invalid Password Reset Token',
        'detail' => 'The password reset link or token is invalid.',
    ],
    'PASSWORD_RESET_TOKEN_EXPIRED' => [
        'title' => 'Password Reset Token Expired',
        'detail' => 'The password reset token has expired. Please request a new link.',
    ],
];
