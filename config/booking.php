<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Modification Cutoff Windows (minutes before lesson start)
    |--------------------------------------------------------------------------
    | Default is 0 (modification allowed anytime before lesson start for
    | non-admin actors). Operators may raise these values via environment
    | variables without changing code or deploying.
    */
    'cancellation_cutoff_minutes' => max(0, (int) env('BOOKING_CANCELLATION_CUTOFF_MINUTES', 0)),
    'reschedule_cutoff_minutes' => max(0, (int) env('BOOKING_RESCHEDULE_CUTOFF_MINUTES', 0)),
];
