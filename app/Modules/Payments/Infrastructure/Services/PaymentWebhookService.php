<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure\Services;

use App\Exceptions\ApiException;
use App\Models\AuditEvent;
use App\Modules\Payments\Domain\SubscriptionState;
use App\Modules\Payments\Infrastructure\Models\PaymentTransaction;
use App\Modules\Payments\Infrastructure\Models\PaymentWebhookEvent;
use App\Modules\Payments\Infrastructure\Models\Subscription;
use App\Services\Outbox\TransactionalOutboxService;
use App\Support\Database\ResilientTransaction;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Validator;

final readonly class PaymentWebhookService
{
    public function __construct(private TransactionalOutboxService $outbox) {}

    /**
     * Verify HMAC-SHA256 webhook signature and replay window BEFORE validating payload fields.
     * When X-Usayd-Webhook-Timestamp is present, it is cryptographically bound into the HMAC input
     * as "{timestamp}.{rawBody}" to prevent replaying an old valid signature with a new timestamp.
     *
     * @return array<string, mixed>
     */
    public function handle(string $provider, string $rawBody, string $signatureHeader, ?string $timestampHeader): array
    {
        if (! preg_match('/^[a-z0-9_-]{2,32}$/', $provider)) {
            throw ApiException::notFound(__('payments.payment_not_found'));
        }

        $this->verifySignatureAndTimestamp($rawBody, $signatureHeader, $timestampHeader);

        $decoded = json_decode($rawBody, true);
        if (! is_array($decoded)) {
            throw ApiException::validation(['payload' => [__('payments.webhook_invalid_state')]]);
        }

        $validator = Validator::make($decoded, [
            'event_id' => ['required', 'string', 'max:128'],
            'type' => ['required', 'string', 'in:payment.succeeded,payment.failed,payment.refunded'],
            'transaction_id' => ['required', 'integer', 'min:1'],
            'amount_minor' => ['nullable', 'integer', 'min:0'],
            'currency_code' => ['nullable', 'string', 'regex:/^[A-Z]{3}$/'],
        ]);

        if ($validator->fails()) {
            throw ApiException::validation($validator->errors()->toArray());
        }

        $v = $validator->validated();
        $payloadHash = hash('sha256', $rawBody);

        $existing = PaymentWebhookEvent::query()
            ->where('provider', $provider)
            ->where('event_id', $v['event_id'])
            ->first();

        if ($existing !== null) {
            return $this->resolveDuplicateEvent($existing, $provider, $v['event_id'], $payloadHash);
        }

        $rejectionAction = null;

        try {
            return ResilientTransaction::run(function () use ($provider, $v, $payloadHash, &$rejectionAction): array {
                $rejectionAction = null;
                PaymentWebhookEvent::query()->create([
                    'provider' => $provider,
                    'event_id' => $v['event_id'],
                    'payload_hash' => $payloadHash,
                    'status' => 'processed',
                    'processed_at' => now()->utc(),
                ]);

                $tx = PaymentTransaction::query()->whereKey((int) $v['transaction_id'])->lockForUpdate()->first();
                if ($tx === null) {
                    throw ApiException::notFound(__('payments.payment_not_found'));
                }

                if ($tx->provider !== $provider) {
                    $rejectionAction = 'webhook.provider_mismatch';
                    throw ApiException::conflict(__('payments.webhook_provider_mismatch'));
                }

                if (array_key_exists('amount_minor', $v) && $v['amount_minor'] !== null && (int) $v['amount_minor'] !== (int) $tx->amount_minor) {
                    $rejectionAction = 'webhook.amount_mismatch';
                    throw ApiException::conflict(__('payments.webhook_amount_mismatch'));
                }

                if (array_key_exists('currency_code', $v) && $v['currency_code'] !== null && strtoupper((string) $v['currency_code']) !== strtoupper((string) $tx->currency_code)) {
                    $rejectionAction = 'webhook.currency_mismatch';
                    throw ApiException::conflict(__('payments.webhook_currency_mismatch'));
                }

                $subId = $tx->subscription_id !== null ? (int) $tx->subscription_id : null;
                $duplicate = false;

                if ($v['type'] === 'payment.succeeded') {
                    if ($tx->status === 'succeeded' && $subId !== null) {
                        $duplicate = true;
                    } elseif ($tx->status !== 'pending') {
                        $rejectionAction = 'webhook.invalid_state';
                        throw ApiException::conflict(__('payments.webhook_invalid_state'));
                    } else {
                        $meta = is_array($tx->metadata) ? $tx->metadata : [];
                        $now = now()->utc();
                        $sub = Subscription::query()->create([
                            'learner_id' => $tx->user_id,
                            'program_id' => $meta['program_id'] ?? null,
                            'plan_code' => (string) ($meta['plan_code'] ?? 'sandbox'),
                            'status' => SubscriptionState::Active->value,
                            'credits_remaining' => (int) ($meta['lessons_per_month'] ?? 4),
                            'currency_code' => $tx->currency_code,
                            'current_period_start' => $now,
                            'current_period_end' => $now->copy()->addMonth(),
                        ]);
                        $subId = (int) $sub->id;
                        $tx->update(['status' => 'succeeded', 'subscription_id' => $subId]);
                        $this->outbox->record(
                            'subscription.activated',
                            'subscription',
                            (string) $subId,
                            ['learner_id' => (int) $tx->user_id, 'transaction_id' => (int) $tx->id, 'provider' => $provider],
                            ['idempotency_key' => "sub-active-{$provider}-{$v['event_id']}"],
                        );
                    }
                } elseif ($v['type'] === 'payment.failed') {
                    if ($tx->status === 'failed') {
                        $duplicate = true;
                    } elseif ($tx->status !== 'pending') {
                        $rejectionAction = 'webhook.invalid_state';
                        throw ApiException::conflict(__('payments.webhook_invalid_state'));
                    } else {
                        $tx->update(['status' => 'failed']);
                        $this->outbox->record(
                            'payment.failed',
                            'payment_transaction',
                            (string) $tx->id,
                            ['user_id' => (int) $tx->user_id, 'transaction_id' => (int) $tx->id, 'provider' => $provider],
                            ['idempotency_key' => "pay-failed-{$provider}-{$v['event_id']}"],
                        );
                    }
                } else {
                    if ($tx->refund_status === 'refunded') {
                        $duplicate = true;
                    } elseif ($tx->status !== 'succeeded') {
                        $rejectionAction = 'webhook.invalid_state';
                        throw ApiException::conflict(__('payments.webhook_invalid_state'));
                    } else {
                        $tx->update(['refund_status' => 'refunded']);
                        if ($subId !== null) {
                            $sub = Subscription::query()->whereKey($subId)->lockForUpdate()->first();
                            if ($sub !== null) {
                                $currentState = SubscriptionState::tryFrom($sub->status);
                                if ($currentState === SubscriptionState::Active || $currentState === SubscriptionState::RefundPending) {
                                    $sub->update(['status' => SubscriptionState::Refunded->value]);
                                }
                            }
                        }
                        $this->outbox->record(
                            'payment.refunded',
                            'payment_transaction',
                            (string) $tx->id,
                            ['user_id' => (int) $tx->user_id, 'transaction_id' => (int) $tx->id, 'subscription_id' => $subId, 'provider' => $provider],
                            ['idempotency_key' => "pay-refunded-{$provider}-{$v['event_id']}"],
                        );
                    }
                }

                AuditEvent::query()->create([
                    'actor_id' => $tx->user_id,
                    'subject_type' => 'payment_transaction',
                    'subject_id' => (string) $tx->id,
                    'action' => "webhook.{$v['type']}",
                    'purpose' => 'Signed payment webhook processed',
                    'metadata' => [
                        'provider' => $provider,
                        'event_id' => $v['event_id'],
                        'subscription_id' => $subId,
                        'duplicate' => $duplicate,
                    ],
                ]);

                return [
                    'duplicate' => $duplicate,
                    'status' => $tx->status,
                    'refund_status' => $tx->refund_status,
                    'subscription_id' => $subId,
                ];
            });
        } catch (ApiException $e) {
            // Persist security/audit events outside the rolled-back webhook transaction.
            if ($e->getStatus() === 409) {
                $txForAudit = PaymentTransaction::query()->whereKey((int) $v['transaction_id'])->first();
                AuditEvent::query()->create([
                    'actor_id' => $txForAudit?->user_id,
                    'subject_type' => 'payment_transaction',
                    'subject_id' => (string) $v['transaction_id'],
                    'action' => $rejectionAction ?? 'webhook.rejected',
                    'purpose' => 'Payment webhook rejected due to invariant conflict',
                    'metadata' => ['provider' => $provider, 'event_id' => $v['event_id'], 'type' => $v['type']],
                ]);
            }
            throw $e;
        } catch (QueryException $e) {
            if (! $this->isDuplicateKeyError($e)) {
                throw $e;
            }

            $existing = PaymentWebhookEvent::query()
                ->where('provider', $provider)
                ->where('event_id', $v['event_id'])
                ->first();

            if ($existing !== null) {
                return $this->resolveDuplicateEvent($existing, $provider, $v['event_id'], $payloadHash);
            }

            throw $e;
        }
    }

    private function verifySignatureAndTimestamp(string $rawBody, string $signatureHeader, ?string $timestampHeader): void
    {
        $secret = (string) config('payments.webhook_secret', '');
        $signature = strtolower(trim($signatureHeader));
        if ($secret === '' || ! preg_match('/^[a-f0-9]{64}$/', $signature)) {
            throw ApiException::unauthorized(__('payments.invalid_webhook_signature'));
        }

        $requireTimestamp = (bool) config('payments.webhook_require_timestamp', false);
        $hasTimestamp = $timestampHeader !== null && trim($timestampHeader) !== '';

        if ($requireTimestamp && ! $hasTimestamp) {
            throw ApiException::unauthorized(__('payments.invalid_webhook_timestamp'));
        }

        if ($hasTimestamp) {
            $ts = trim($timestampHeader);
            if (! ctype_digit($ts)) {
                throw ApiException::unauthorized(__('payments.invalid_webhook_timestamp'));
            }
            $tolerance = max(1, (int) config('payments.webhook_tolerance_seconds', 300));
            if (abs(now()->utc()->timestamp - (int) $ts) > $tolerance) {
                throw ApiException::unauthorized(__('payments.invalid_webhook_timestamp'));
            }
            $expected = hash_hmac('sha256', "{$ts}.{$rawBody}", $secret);
        } else {
            $expected = hash_hmac('sha256', $rawBody, $secret);
        }

        if (! hash_equals($expected, $signature)) {
            throw ApiException::unauthorized(__('payments.invalid_webhook_signature'));
        }
    }

    /** @return array<string, mixed> */
    private function resolveDuplicateEvent(PaymentWebhookEvent $existing, string $provider, string $eventId, string $payloadHash): array
    {
        if (! hash_equals($existing->payload_hash, $payloadHash)) {
            AuditEvent::query()->create([
                'actor_id' => null,
                'subject_type' => 'payment_webhook_event',
                'subject_id' => (string) $existing->id,
                'action' => 'webhook.payload_mismatch',
                'purpose' => 'Duplicate webhook event ID received with mismatched payload hash',
                'metadata' => ['provider' => $provider, 'event_id' => $eventId],
            ]);
            throw ApiException::conflict(__('payments.webhook_payload_mismatch'));
        }

        return ['duplicate' => true, 'event_id' => $eventId];
    }

    private function isDuplicateKeyError(QueryException $e): bool
    {
        $driverCode = (int) ($e->errorInfo[1] ?? 0);

        return $driverCode === 1062 || str_contains(strtolower($e->getMessage()), 'unique constraint failed');
    }
}
