<?php

return [
    'errors' => [
        'booking_slot_unavailable' => 'The selected slot is no longer available.',
        'booking_slot_elapsed' => 'The selected slot has already started or passed.',
        'booking_entitlement_unavailable' => 'No active subscription credit is available for this booking.',
        'booking_learner_overlap' => 'You already have another lesson scheduled during this time.',
        'booking_teacher_unavailable' => 'The selected teacher is not currently available for booking.',
        'booking_program_mismatch' => 'The selected slot does not match the booking program.',
        'booking_cannot_be_cancelled' => 'This booking can no longer be cancelled.',
        'booking_cannot_be_rescheduled' => 'This booking can no longer be rescheduled.',
        'booking_already_started' => 'Bookings that have already started cannot be modified.',
        'booking_same_slot' => 'Please choose a different slot to reschedule this booking.',
        'availability_slot_overlap' => 'This availability slot overlaps with an existing slot.',
        'availability_slot_booked' => 'This availability slot has an active booking and cannot be deleted.',
        'availability_slot_has_history' => 'This availability slot is linked to past booking history and cannot be deleted.',
        'availability_teacher_invalid' => 'The specified user is not an active teacher account.',
        'dst_gap' => 'The requested local time does not exist due to a daylight saving time transition.',
        'dst_ambiguous_needs_resolution' => 'The requested local time occurs twice due to daylight saving time. Please specify dst_resolution.',
        'booking_invalid_timezone' => 'The provided timezone identifier is invalid.',
    ],
    'validation' => [
        'max_query_range' => 'Maximum query range is 31 days.',
        'slot_must_be_future' => 'Availability slot must start in the future.',
        'slot_end_after_start' => 'Each slot must start in the future and end after it starts.',
        'slot_duration_range' => 'Availability slot duration must be between :min and :max minutes.',
        'invalid_teacher' => 'The selected user must be an active teacher.',
        'invalid_timezone' => 'The provided timezone must be a valid IANA timezone identifier.',
        'invalid_datetime' => 'The provided date/time value is invalid.',
        'dst_resolution_invalid' => 'The dst_resolution must be "earlier", "later", or a valid matching UTC offset.',
    ],
];
