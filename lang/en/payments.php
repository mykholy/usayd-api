<?php

declare(strict_types=1);

return [
    'sandbox_disabled' => 'Sandbox payments are currently disabled.',
    'invalid_webhook_signature' => 'The payment webhook signature is missing or invalid.',
    'invalid_webhook_timestamp' => 'The payment webhook timestamp is missing, malformed, or outside the allowed replay window.',
    'webhook_provider_mismatch' => 'The webhook provider does not match the payment transaction provider.',
    'webhook_payload_mismatch' => 'A webhook event with this identifier was already processed with a different payload.',
    'webhook_amount_mismatch' => 'The webhook payment amount does not match the recorded transaction amount.',
    'webhook_currency_mismatch' => 'The webhook payment currency does not match the recorded transaction currency.',
    'webhook_invalid_state' => 'The payment transaction cannot transition to the requested webhook state.',
    'subscription_invalid_transition' => 'This subscription cannot perform the requested action in its current status.',
    'subscription_already_cancelled' => 'This subscription has already been cancelled.',
    'refund_not_eligible' => 'This subscription has no succeeded payment eligible for a refund request.',
    'refund_already_requested' => 'A refund has already been requested or completed for this payment.',
    'quote_overrides_prohibited' => 'Discount and tax amounts are calculated by the server and cannot be supplied by the client.',
    'invalid_quote_amounts' => 'The computed quote amounts are invalid.',
    'payment_plan_unavailable' => 'The requested pricing plan is not available.',
    'payment_not_found' => 'The requested payment transaction was not found.',
    'subscription_not_found' => 'The requested subscription was not found.',
    'receipt_unavailable' => 'A receipt is only available for succeeded payments.',
    'receipt_tax_note' => 'Sandbox payment receipt. Commercial tax handling is pending owner and legal approval.',
];
