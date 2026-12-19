<?php

namespace App\Services;

use App\Models\Organization;
use App\Models\OrganizationBillingCustomer;
use App\Models\OrganizationSubscription;
use App\Models\SubscriptionPlanPrice;
use App\Notifications\OrganizationSubscriptionPaymentAfterExpiry;
use App\Notifications\OrganizationSubscriptionRenewed;
use App\Notifications\OrganizationSubscriptionUpgraded;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use RuntimeException;

class SubscriptionWebhookProcessor
{
    public function __construct(
        private readonly BillingGatewayResolver $gatewayResolver,
    ) {}

    /**
     * @param  array<string, mixed>  $event
     */
    public function process(string $provider, array $event): void
    {
        if (! is_string($event['id'] ?? null) || ! is_string($event['type'] ?? null)) {
            throw new RuntimeException('The billing provider returned an event without a valid identifier or type.');
        }

        $renewedSubscriptionId = null;
        $upgradedSubscriptionId = null;
        $latePaymentSubscriptionId = null;
        $previousPlanName = null;

        DB::transaction(function () use (
            $provider,
            $event,
            &$renewedSubscriptionId,
            &$upgradedSubscriptionId,
            &$latePaymentSubscriptionId,
            &$previousPlanName,
        ): void {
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

            // Idempotency guard: if verification already activated this exact checkout, do not re-process dates or resend emails.
            $incomingReference = $event['checkout_reference'] ?? null;
            if ($subscription->status === 'active'
                && ($event['status'] ?? null) === 'active'
                && is_string($incomingReference)
                && $incomingReference !== ''
                && $incomingReference === $subscription->checkout_reference) {
                $metadataChanges = [];
                if (is_string($event['provider_subscription_id'] ?? null) && $subscription->provider_subscription_id === null) {
                    $metadataChanges['provider_subscription_id'] = $event['provider_subscription_id'];
                }
                if (is_string($event['provider_management_token'] ?? null) && $subscription->provider_management_token === null) {
                    $metadataChanges['provider_management_token'] = $event['provider_management_token'];
                }
                if ($metadataChanges !== []) {
                    $subscription->update($metadataChanges);
                }

                return;
            }

            $upgradeSource = null;
            if ($subscription->upgrade_from_subscription_id !== null
                && ($event['status'] ?? null) === 'active') {
                $upgradeSource = OrganizationSubscription::query()
                    ->with('plan')
                    ->whereKey($subscription->upgrade_from_subscription_id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $subscription->loadMissing('plan');

                if ($upgradeSource->organization_id !== $subscription->organization_id
                    || $upgradeSource->plan->is_free
                    || $subscription->plan->is_free
                    || $subscription->plan->sort_order <= $upgradeSource->plan->sort_order) {
                    throw new RuntimeException('The confirmed subscription upgrade does not match the eligible plan change.');
                }

                $previousPlanName = $upgradeSource->plan->name;
            }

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
            $renewalReference = $event['checkout_reference'] ?? null;
            $isExistingSubscriptionRenewal = $subscription->renewal_for_subscription_id === null
                && $subscription->status === 'active'
                && ($event['status'] ?? null) === 'active'
                && $subscription->current_period_end !== null
                && $changes['current_period_end'] !== null
                && $changes['current_period_end']->gt($subscription->current_period_end)
                && is_string($renewalReference)
                && $renewalReference !== $subscription->last_renewal_reference;

            $authorizationCode = $event['provider_authorization_code'] ?? null;
            $authorizationIsReusable = ($event['provider_authorization_reusable'] ?? false) === true;
            if ($subscription->auto_renew_consent_at !== null
                && $authorizationIsReusable
                && is_string($authorizationCode)
                && $authorizationCode !== '') {
                $changes['provider_authorization_code'] = $authorizationCode;
                $changes['billing_email'] = is_string($event['billing_email'] ?? null)
                    ? $event['billing_email']
                    : $subscription->billing_email;
            }

            $storedAuthorizationCode = $changes['provider_authorization_code']
                ?? $subscription->provider_authorization_code;
            $hasReusableAuthorization = is_string($storedAuthorizationCode)
                && $storedAuthorizationCode !== ''
                && $subscription->auto_renew_consent_at !== null
                && $this->gatewayResolver
                    ->forProvider($provider)
                    ->supportsAutomaticRenewalCurrency(
                        (string) ($changes['currency_code'] ?? $subscription->currency_code),
                    );

            if (($event['status'] ?? null) === 'active'
                && $subscription->status === 'pending'
                && $subscription->auto_renew_consent_at !== null) {
                $changes['auto_renew'] = $hasReusableAuthorization;
            } elseif (($changes['auto_renew'] ?? false) === true && ! $hasReusableAuthorization) {
                $changes['auto_renew'] = false;
            }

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

            $latePayment = false;
            if (($event['status'] ?? null) === 'active' && $upgradeSource) {
                $periodEnd = $upgradeSource->current_period_end;
                if (! $periodEnd || ! $periodEnd->isFuture()) {
                    $latePayment = true;
                    $changes['status'] = 'expired';
                    $changes['auto_renew'] = false;
                    $changes['current_period_start'] = $upgradeSource->current_period_start;
                    $changes['current_period_end'] = $periodEnd;
                    $changes['expired_at'] = $periodEnd ?? now();
                } else {
                    $changes['amount_minor'] = $subscription->price?->amount_minor
                        ?? $subscription->amount_minor;
                    $changes['current_period_start'] = $upgradeSource->current_period_start;
                    $changes['current_period_end'] = $periodEnd;
                }
            } elseif (($event['status'] ?? null) === 'active'
                && $subscription->renewal_for_subscription_id !== null) {
                $renewalSource = OrganizationSubscription::query()
                    ->whereKey($subscription->renewal_for_subscription_id)
                    ->lockForUpdate()
                    ->first();
                $periodAnchor = $renewalSource?->current_period_end;
                $isScheduledAutoRenewal = str_starts_with($subscription->checkout_reference ?? '', 'orgrenew_');
                $paymentAt = $this->timestamp($event['period_start'] ?? null);

                if ($isScheduledAutoRenewal
                    && (! $periodAnchor || ! $paymentAt || ! $paymentAt->lt($periodAnchor))) {
                    $latePayment = true;
                    $changes['status'] = 'expired';
                    $changes['auto_renew'] = false;
                    $changes['current_period_start'] = $renewalSource?->current_period_start;
                    $changes['current_period_end'] = $periodAnchor;
                    $changes['expired_at'] = $periodAnchor ?? now();
                } else {
                    $periodStart = $isScheduledAutoRenewal
                        ? $periodAnchor
                        : ($periodAnchor && $periodAnchor->isFuture() ? $periodAnchor : now());
                    $changes['current_period_start'] = $periodStart;
                    $changes['current_period_end'] = $periodStart->copy()->addMonthNoOverflow();
                }
            } elseif (($event['status'] ?? null) === 'active' && ! $changes['current_period_end']) {
                $periodStart = $changes['current_period_start'] ?? now();
                $changes['current_period_start'] = $periodStart;
                $changes['current_period_end'] = $periodStart->copy()->addMonthNoOverflow();
            }

            if (in_array($changes['status'], ['active', 'past_due'], true)) {
                $organization->subscriptions()
                    ->where('id', '!=', $subscription->id)
                    ->whereIn('status', ['active', 'past_due', 'pending'])
                    ->update([
                        'status' => 'expired',
                        'expired_at' => now(),
                        'updated_at' => now(),
                    ]);
            }

            if (($changes['status'] ?? null) === 'active'
                && $subscription->renewal_for_subscription_id !== null
                && $subscription->renewal_notice_sent_at === null) {
                $changes['renewal_notice_sent_at'] = now();
                $renewedSubscriptionId = $subscription->id;
            }

            if ($isExistingSubscriptionRenewal) {
                $changes['last_renewal_reference'] = $renewalReference;
                $renewedSubscriptionId = $subscription->id;
            }

            if ($upgradeSource && ($changes['status'] ?? null) === 'active') {
                $upgradedSubscriptionId = $subscription->id;
            }

            $subscription->update($changes);
            if ($latePayment) {
                $latePaymentSubscriptionId = $subscription->id;
                Log::warning('A subscription payment was confirmed after its billing period ended and was not activated.', [
                    'organization_id' => $organization->id,
                    'subscription_id' => $subscription->id,
                    'provider' => $provider,
                ]);
            }

            if (in_array($event['status'] ?? null, ['cancelled', 'past_due'], true)
                && $subscription->renewal_for_subscription_id !== null) {
                $subscription->update(['auto_renew' => false]);
            }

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

        if ($renewedSubscriptionId !== null) {
            $subscription = OrganizationSubscription::query()
                ->with(['organization.billingManagers.user', 'plan'])
                ->findOrFail($renewedSubscriptionId);
            $recipients = $subscription->organization->billingManagers
                ->pluck('user')
                ->filter()
                ->unique('id');

            if ($recipients->isNotEmpty()) {
                Notification::send(
                    $recipients,
                    (new OrganizationSubscriptionRenewed($subscription))->afterCommit(),
                );
            }
        }

        if ($upgradedSubscriptionId !== null) {
            $subscription = OrganizationSubscription::query()
                ->with(['organization.billingManagers.user', 'plan'])
                ->findOrFail($upgradedSubscriptionId);
            $recipients = $subscription->organization->billingManagers
                ->pluck('user')
                ->filter()
                ->unique('id');

            if ($recipients->isNotEmpty()) {
                Notification::send(
                    $recipients,
                    (new OrganizationSubscriptionUpgraded($subscription, $previousPlanName ?? 'Starter'))->afterCommit(),
                );
            }
        }

        if ($latePaymentSubscriptionId !== null) {
            $subscription = OrganizationSubscription::query()
                ->with(['organization.billingManagers.user', 'plan'])
                ->findOrFail($latePaymentSubscriptionId);
            $recipients = $subscription->organization->billingManagers
                ->pluck('user')
                ->filter()
                ->unique('id');

            if ($recipients->isNotEmpty()) {
                Notification::send(
                    $recipients,
                    (new OrganizationSubscriptionPaymentAfterExpiry($subscription))->afterCommit(),
                );
            }
        }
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
