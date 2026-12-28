<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure\Services;

use App\Exceptions\ApiException;
use App\Models\AuditEvent;
use App\Models\User;
use App\Modules\Payments\Infrastructure\Models\PaymentTransaction;
use App\Modules\Payments\Infrastructure\Models\Subscription;

final readonly class PaymentReadService
{
    /**
     * @param  array<string, mixed>  $filters
     * @return array{data: list<array<string, mixed>>, meta: array<string, int>}
     */
    public function listOwn(User $user, array $filters): array
    {
        $page = (int) ($filters['page'] ?? 1);
        $perPage = (int) ($filters['per_page'] ?? 20);

        $query = PaymentTransaction::query()->where('user_id', $user->id);
        if (! empty($filters['status'])) {
            $query->where('status', (string) $filters['status']);
        }
        if (! empty($filters['refund_status'])) {
            $query->where('refund_status', (string) $filters['refund_status']);
        }

        $total = (clone $query)->count();
        $items = $query->orderByDesc('id')->forPage($page, $perPage)->get();

        return [
            'data' => $items->map(fn (PaymentTransaction $tx): array => $this->presentPayment($tx))->values()->all(),
            'meta' => [
                'total' => $total,
                'per_page' => $perPage,
                'current_page' => $page,
                'last_page' => max(1, (int) ceil($total / $perPage)),
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function receipt(User $user, string $paymentId): array
    {
        if (! ctype_digit($paymentId)) {
            throw ApiException::notFound(__('payments.payment_not_found'));
        }

        $tx = PaymentTransaction::query()->whereKey((int) $paymentId)->first();
        if ($tx === null) {
            throw ApiException::notFound(__('payments.payment_not_found'));
        }
        if (! $user->isAdmin() && (int) $tx->user_id !== (int) $user->id) {
            throw ApiException::forbidden();
        }
        if ($tx->status !== 'succeeded') {
            throw ApiException::conflict(__('payments.receipt_unavailable'));
        }

        $meta = is_array($tx->metadata) ? $tx->metadata : [];
        $auditTimes = AuditEvent::query()
            ->where('subject_type', 'payment_transaction')
            ->where('subject_id', (string) $tx->id)
            ->whereIn('action', ['webhook.payment.succeeded', 'webhook.payment.refunded'])
            ->orderBy('id')
            ->get(['action', 'created_at'])
            ->keyBy('action');

        $paidAt = $auditTimes->get('webhook.payment.succeeded')?->created_at ?? $tx->updated_at;
        $refundedAt = $tx->refund_status === 'refunded'
            ? ($auditTimes->get('webhook.payment.refunded')?->created_at ?? $tx->updated_at)
            : null;
        $amount = (int) $tx->amount_minor;

        return [
            'receipt_number' => sprintf('USYD-RCPT-%08d', (int) $tx->id),
            'payment_id' => (int) $tx->id,
            'subscription_id' => $tx->subscription_id !== null ? (int) $tx->subscription_id : null,
            'plan_code' => isset($meta['plan_code']) ? (string) $meta['plan_code'] : null,
            'market_code' => $tx->market_code,
            'provider' => $tx->provider,
            'is_sandbox' => $tx->provider === 'sandbox',
            'status' => $tx->status,
            'refund_status' => $tx->refund_status,
            'currency_code' => $tx->currency_code,
            'subtotal_minor' => $amount,
            'discount_minor' => 0,
            'tax_minor' => 0,
            'total_minor' => $amount,
            'tax_note' => __('payments.receipt_tax_note'),
            'issued_at' => $tx->created_at?->toIso8601String(),
            'paid_at' => $paidAt?->toIso8601String(),
            'refunded_at' => $refundedAt?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public function creditHistory(User $user, string $subscriptionId): array
    {
        if (! ctype_digit($subscriptionId)) {
            throw ApiException::notFound(__('payments.subscription_not_found'));
        }

        $sub = Subscription::query()->whereKey((int) $subscriptionId)->first();
        if ($sub === null) {
            throw ApiException::notFound(__('payments.subscription_not_found'));
        }
        if (! $user->isAdmin() && (int) $sub->learner_id !== (int) $user->id) {
            throw ApiException::forbidden();
        }

        $txIds = PaymentTransaction::query()
            ->where('subscription_id', $sub->id)
            ->pluck('id')
            ->map(fn ($id): string => (string) $id)
            ->all();

        $events = AuditEvent::query()
            ->where(function ($query) use ($sub, $txIds): void {
                $query->where(function ($q) use ($sub): void {
                    $q->where('subject_type', 'subscription')
                        ->where('subject_id', (string) $sub->id);
                });
                if ($txIds !== []) {
                    $query->orWhere(function ($q) use ($txIds): void {
                        $q->where('subject_type', 'payment_transaction')
                            ->whereIn('subject_id', $txIds)
                            ->where('action', 'like', 'webhook.payment.%');
                    });
                }
            })
            ->orderBy('id')
            ->get(['id', 'action', 'subject_type', 'subject_id', 'metadata', 'created_at']);

        return [
            'subscription_id' => (int) $sub->id,
            'status' => $sub->status,
            'credits_remaining' => (int) $sub->credits_remaining,
            'events' => $events->map(function (AuditEvent $event): array {
                $meta = is_array($event->metadata) ? $event->metadata : [];

                return [
                    'id' => (int) $event->id,
                    'action' => $event->action,
                    'subject_type' => $event->subject_type,
                    'subject_id' => $event->subject_id,
                    'status' => isset($meta['status']) ? (string) $meta['status'] : null,
                    'reason' => isset($meta['reason']) ? (string) $meta['reason'] : null,
                    'occurred_at' => $event->created_at?->toIso8601String(),
                ];
            })->values()->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function presentPayment(PaymentTransaction $tx): array
    {
        $meta = is_array($tx->metadata) ? $tx->metadata : [];

        return [
            'id' => (int) $tx->id,
            'payment_id' => (int) $tx->id,
            'subscription_id' => $tx->subscription_id !== null ? (int) $tx->subscription_id : null,
            'plan_code' => isset($meta['plan_code']) ? (string) $meta['plan_code'] : null,
            'market_code' => $tx->market_code,
            'provider' => $tx->provider,
            'status' => $tx->status,
            'refund_status' => $tx->refund_status,
            'amount_minor' => (int) $tx->amount_minor,
            'currency_code' => $tx->currency_code,
            'created_at' => $tx->created_at?->toIso8601String(),
            'updated_at' => $tx->updated_at?->toIso8601String(),
        ];
    }
}
