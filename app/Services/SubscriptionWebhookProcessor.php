<?php

namespace App\Services;

use App\Models\Organization;
use App\Models\OrganizationBillingCustomer;
use App\Models\OrganizationSubscription;
use App\Models\SubscriptionPlanPrice;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class SubscriptionWebhookProcessor
{
    /**
     * @param  array<string, mixed>  $event
     */
    public function process(string $provider, array $event): void
    {
        if (! is_string($event['id'] ?? null) || ! is_string($event['type'] ?? null)) {
            throw new RuntimeException('The billing provider returned an event without a valid identifier or type.');
        }

        DB::transaction(function () use ($provider, $event): void {
            $now = now();
            $inserted = DB::table('payment_webhook_events')->insertOrIgnore([
                'provider' => $provider,
                'event_id' => $event['id'],
                'event_type' => $event['type'],
                'processed_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            if ($inserted === 0) {
                return;
            }

            $subscription = $this->findSubscription($provider, $event);
            if (! $subscription) {
                return;
            }

            $organization = Organization::query()
                ->whereKey($subscription->organization_id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertPaymentMatchesSubscription($subscription, $event);

            $price = $this->findPrice($provider, $event['provider_plan_id'] ?? null);
            $changes = [
                'provider' => $provider,
                'provider_subscription_id' => $event['provider_subscription_id']
                    ?? $subscription->provider_subscription_id,
                'status' => $event['status'] ?? $subscription->status,
                'current_period_start' => $this->timestamp($event['period_start'] ?? null)
                    ?? $subscription->current_period_start,
                'current_period_end' => $this->timestamp($event['period_end'] ?? null)
                    ?? $subscription->current_period_end,
                'auto_renew' => $event['auto_renew'] ?? $subscription->auto_renew,
                'cancel_at_period_end' => $event['cancel_at_period_end']
                    ?? $subscription->cancel_at_period_end,
                'canceled_at' => ($event['auto_renew'] ?? null) === false
                    ? ($subscription->canceled_at ?? now())
                    : (($event['auto_renew'] ?? null) === true ? null : $subscription->canceled_at),
                'expired_at' => match ($event['status'] ?? null) {
                    'expired' => now(),
                    'active', 'past_due' => null,
                    default => $subscription->expired_at,
                },
            ];

            if (is_string($event['provider_subscription_id'] ?? null)) {
                $changes['provider_subscription_id'] = $event['provider_subscription_id'];
            }

            if (is_string($event['provider_management_token'] ?? null)) {
                $changes['provider_management_token'] = $event['provider_management_token'];
            }

            if ($price) {
                $changes['subscription_plan_id'] = $price->subscription_plan_id;
                $changes['subscription_plan_price_id'] = $price->id;
                $changes['currency_code'] = $price->currency->currency_code;
                $changes['amount_minor'] = $price->amount_minor;
            }

            if (($event['status'] ?? null) === 'active' && ! $changes['current_period_end']) {
                $periodStart = $changes['current_period_start'] ?? now();
                $changes['current_period_start'] = $periodStart;
                $changes['current_period_end'] = $periodStart->copy()->addMonthNoOverflow();
            }

            if (in_array($event['status'] ?? null, ['active', 'past_due'], true)) {
                $organization->subscriptions()
                    ->where('id', '!=', $subscription->id)
                    ->whereIn('status', ['active', 'past_due', 'pending'])
                    ->update([
                        'status' => 'expired',
                        'expired_at' => now(),
                        'updated_at' => now(),
                    ]);
            }

            $subscription->update($changes);

            if (is_string($event['provider_customer_id'] ?? null)) {
                OrganizationBillingCustomer::query()->updateOrCreate(
                    [
                        'organization_id' => $organization->id,
                        'provider' => $provider,
                    ],
                    ['provider_customer_id' => $event['provider_customer_id']],
                );
            }
        });
    }

    /**
     * @param  array<string, mixed>  $event
     */
    private function findSubscription(string $provider, array $event): ?OrganizationSubscription
    {
        $query = OrganizationSubscription::query()->where('provider', $provider);
        $localId = $event['local_subscription_id'] ?? null;

        if (is_numeric($localId)) {
            $query->whereKey((int) $localId);
        } elseif (is_string($event['provider_subscription_id'] ?? null)) {
            $query->where('provider_subscription_id', $event['provider_subscription_id']);
        } elseif (is_string($event['checkout_reference'] ?? null)) {
            $query->where('checkout_reference', $event['checkout_reference']);
        } else {
            return null;
        }

        return $query->lockForUpdate()->first();
    }

    private function findPrice(string $provider, mixed $providerPlanId): ?SubscriptionPlanPrice
    {
        if (! is_string($providerPlanId) || $providerPlanId === '') {
            return null;
        }

        $price = SubscriptionPlanPrice::query()
            ->where('provider_plan_id', $providerPlanId)
            ->whereHas('currency', fn ($query) => $query->where('payment_gateway', $provider))
            ->with('currency')
            ->first();

        if (! $price) {
            throw new RuntimeException('The billing provider returned a plan that is not configured in the catalog.');
        }

        return $price;
    }

    /**
     * @param  array<string, mixed>  $event
     */
    private function assertPaymentMatchesSubscription(OrganizationSubscription $subscription, array $event): void
    {
        $currencyCode = $event['currency_code'] ?? null;
        if (is_string($currencyCode)
            && is_string($subscription->currency_code)
            && strtoupper($subscription->currency_code) !== strtoupper($currencyCode)) {
            throw new RuntimeException('The billing provider charged a currency that does not match the subscription.');
        }

        $amountMinor = $event['amount_minor'] ?? null;
        if (is_numeric($amountMinor)
            && is_numeric($subscription->amount_minor)
            && (int) $subscription->amount_minor !== (int) $amountMinor) {
            throw new RuntimeException('The billing provider charged an amount that does not match the subscription.');
        }
    }

    private function timestamp(mixed $value): ?Carbon
    {
        if (! is_numeric($value)) {
            return null;
        }

        return now()->setTimestamp((int) $value);
    }
}
