<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure\Services;

use App\Exceptions\ApiException;
use App\Models\AuditEvent;
use App\Models\User;
use App\Modules\Catalog\Contracts\PricingPlanQuoteReader;
use App\Modules\Payments\Domain\SubscriptionState;
use App\Modules\Payments\Infrastructure\Models\PaymentTransaction;
use App\Modules\Payments\Infrastructure\Models\Subscription;
use App\Services\Outbox\TransactionalOutboxService;
use App\Support\Database\ResilientTransaction;

final readonly class SubscriptionLifecycleService
{
    public function __construct(
        private PricingPlanQuoteReader $plans,
        private TransactionalOutboxService $outbox,
    ) {}

    /** @return array<string, mixed> */
    public function renew(User $user, string $subscriptionId, ?string $reason = null): array
    {
        if (! config('payments.sandbox_enabled', false)) {
            throw ApiException::forbidden(__('payments.sandbox_disabled'));
        }

        return $this->mutate($user, $subscriptionId, 'renew', $reason);
    }

    /** @return array<string, mixed> */
    public function cancel(User $user, string $subscriptionId, ?string $reason = null): array
    {
        return $this->mutate($user, $subscriptionId, 'cancel', $reason);
    }

    /** @return array<string, mixed> */
    public function refundRequest(User $user, string $subscriptionId, ?string $reason = null): array
    {
        return $this->mutate($user, $subscriptionId, 'refund_request', $reason);
    }

    /** @return array<string, mixed> */
    private function mutate(User $user, string $subscriptionId, string $op, ?string $reason): array
    {
        if (! ctype_digit($subscriptionId)) {
            throw ApiException::notFound();
        }

        return ResilientTransaction::run(function () use ($subscriptionId, $user, $op, $reason): array {
            $sub = Subscription::query()->whereKey((int) $subscriptionId)->lockForUpdate()->first();
            if ($sub === null) {
                throw ApiException::notFound();
            }
            if (! $user->isAdmin() && (int) $sub->learner_id !== (int) $user->id) {
                throw ApiException::forbidden();
            }

            $currentState = SubscriptionState::tryFrom($sub->status);
            $latestTx = PaymentTransaction::query()
                ->where('subscription_id', $sub->id)
                ->latest('id')
                ->lockForUpdate()
                ->first();

            $refundRequested = false;

            if ($op === 'renew') {
                if ($currentState !== SubscriptionState::Active && $currentState !== SubscriptionState::RenewalDue) {
                    throw ApiException::conflict(__('payments.subscription_invalid_transition'));
                }
                $creditsToAdd = $this->resolveRenewalCredits($sub, $latestTx);
                $base = $sub->current_period_end && $sub->current_period_end->isFuture()
                    ? $sub->current_period_end
                    : now()->utc();
                $sub->update([
                    'status' => SubscriptionState::Active->value,
                    'current_period_end' => $base->copy()->addMonth(),
                    'credits_remaining' => (int) $sub->credits_remaining + $creditsToAdd,
                ]);
                $refundRequested = in_array($latestTx?->refund_status, ['requested', 'refunded'], true);
                $this->outbox->record(
                    'subscription.renewed',
                    'subscription',
                    (string) $sub->id,
                    ['learner_id' => (int) $sub->learner_id, 'credits_added' => $creditsToAdd],
                );
            } elseif ($op === 'cancel') {
                if ($currentState === SubscriptionState::Cancelled) {
                    throw ApiException::conflict(__('payments.subscription_already_cancelled'));
                }
                if ($currentState === null || ! $currentState->allowsTransitionTo(SubscriptionState::Cancelled)) {
                    throw ApiException::conflict(__('payments.subscription_invalid_transition'));
                }
                $sub->update(['status' => SubscriptionState::Cancelled->value]);
                $refundRequested = in_array($latestTx?->refund_status, ['requested', 'refunded'], true);
                $this->outbox->record(
                    'subscription.cancelled',
                    'subscription',
                    (string) $sub->id,
                    ['learner_id' => (int) $sub->learner_id, 'actor_id' => (int) $user->id],
                );
            } else {
                if ($latestTx === null || $latestTx->status !== 'succeeded') {
                    throw ApiException::conflict(__('payments.refund_not_eligible'));
                }
                if (in_array($latestTx->refund_status, ['requested', 'refunded'], true)) {
                    throw ApiException::conflict(__('payments.refund_already_requested'));
                }
                if ($currentState === null || ! $currentState->allowsTransitionTo(SubscriptionState::RefundPending)) {
                    throw ApiException::conflict(__('payments.subscription_invalid_transition'));
                }
                $latestTx->update(['refund_status' => 'requested']);
                $sub->update(['status' => SubscriptionState::RefundPending->value]);
                $refundRequested = true;
                $this->outbox->record(
                    'payment.refund_requested',
                    'payment_transaction',
                    (string) $latestTx->id,
                    ['user_id' => (int) $sub->learner_id, 'subscription_id' => (int) $sub->id],
                );
            }

            AuditEvent::query()->create([
                'actor_id' => $user->id,
                'subject_type' => 'subscription',
                'subject_id' => (string) $sub->id,
                'action' => "subscription.{$op}",
                'purpose' => "Subscription {$op} via API",
                'metadata' => [
                    'reason' => $reason !== null ? mb_substr($reason, 0, 500) : null,
                    'status' => $sub->status,
                ],
            ]);

            return [
                'id' => (int) $sub->id,
                'status' => $sub->status,
                'credits_remaining' => (int) $sub->credits_remaining,
                'current_period_end' => $sub->current_period_end?->toIso8601String(),
                'refund_requested' => $refundRequested,
            ];
        });
    }

    private function resolveRenewalCredits(Subscription $sub, ?PaymentTransaction $latestTx): int
    {
        $meta = $latestTx !== null && is_array($latestTx->metadata) ? $latestTx->metadata : [];
        $fromMeta = isset($meta['lessons_per_month']) ? (int) $meta['lessons_per_month'] : 0;
        if ($fromMeta > 0) {
            return $fromMeta;
        }

        $plan = $this->plans->findActivePlanForCheckout($sub->plan_code, $latestTx?->market_code);
        if ($plan !== null && $plan['lessons_per_month'] > 0) {
            return $plan['lessons_per_month'];
        }

        return 4;
    }
}
