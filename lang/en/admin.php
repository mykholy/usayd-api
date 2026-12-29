<?php

return [
    'self_modification_forbidden' => 'Administrators cannot suspend their own account or remove their own admin role.',
    'user_updated' => 'User account updated successfully.',
    'subscription_updated' => 'Subscription updated successfully.',
    'subscription_negative_credits' => 'Credit adjustment cannot reduce remaining credits below zero.',
    'refund_not_pending' => 'This payment does not have a pending refund request eligible for review.',
    'refund_approved' => 'Refund request approved and recorded.',
    'refund_rejected' => 'Refund request rejected and recorded.',
    'at_least_one_field_required' => 'Provide at least one field to update.',
    'roles' => [
        'learner' => [
            'label' => 'Learner',
            'description' => 'Adult student able to browse programs, manage subscriptions, book lessons, join classrooms, and view published reports.',
        ],
        'teacher' => [
            'label' => 'Teacher',
            'description' => 'Verified instructor able to publish availability, conduct lessons, record attendance, and publish lesson reports.',
        ],
        'academic' => [
            'label' => 'Academic Supervisor',
            'description' => 'Academic oversight role with scoped access to learning plans, teacher quality, and curriculum review.',
        ],
        'support' => [
            'label' => 'Support',
            'description' => 'Operational support role assisting learners and teachers with bookings and account issues.',
        ],
        'finance' => [
            'label' => 'Finance',
            'description' => 'Financial oversight role for payment reconciliation, billing review, and refund auditing.',
        ],
        'admin' => [
            'label' => 'Administrator',
            'description' => 'Full platform operations role with audited access to catalog, users, feature flags, and operational controls.',
        ],
    ],
];
