<?php

namespace App\Services;

use App\Models\OrganizationSubscription;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class SubscriptionRenewalService
{
    public function __construct(
        private readonly BillingGatewayResolver $gatewayResolver,
        private readonly SubscriptionPaymentVerificationService $paymentVerifier,
    ) {}

    public function initiateDueRenewals(): int
    {
        $initiated = 0;
        $now = now();

        OrganizationSubscription::query()
            ->whereIn('status', ['active', 'past_due'])
            ->where('auto_renew', true)
            ->whereNotNull('auto_renew_consent_at')
            ->where('cancel_at_period_end', false)
            ->whereNull('provider_subscription_id')
            ->whereNotNull('current_period_end')
            ->where('current_period_end', '>', $now)
            ->where('current_period_end', '<=', $now->copy()->addDay())
            ->whereIn('provider', ['paystack', 'flutterwave'])
            ->orderBy('id')
            ->lazyById(100)
            ->each(function (OrganizationSubscription $subscription) use (&$initiated, $now): void {
                $slot = $this->dueSlot($subscription->current_period_end, $now);
                if (! $slot) {
                    return;
                }

                $attempt = $this->createRenewalAttempt($subscription, $slot, $now);
                if (! $attempt) {
                    return;
                }

                $initiated++;

                try {
                    $transactionId = $this->gatewayResolver
                        ->forProvider($attempt->provider)
                        ->chargeRenewal($attempt);
                    $this->paymentVerifier->verify($attempt, $transactionId);
                } catch (HttpClientException|RuntimeException $exception) {
                    Log::warning('Automatic organization subscription renewal could not be completed.', [
                        'organization_id' => $subscription->organization_id,
                        'subscription_id' => $subscription->id,
                        'renewal_attempt_id' => $attempt->id,
                        'provider' => $attempt->provider,
                        'exception' => $exception::class,
                    ]);
                }
            });

        return $initiated;
    }

    private function createRenewalAttempt(
        OrganizationSubscription $subscription,
        Carbon $slot,
        Carbon $now,
    ): ?OrganizationSubscription {
        return DB::transaction(function () use ($subscription, $slot, $now): ?OrganizationSubscription {
            $source = OrganizationSubscription::query()
                ->whereKey($subscription->id)
                ->lockForUpdate()
                ->first();
            $periodEnd = $source?->current_period_end;

            if (! $source
                || ! in_array($source->status, ['active', 'past_due'], true)
                || ! $source->auto_renew
                || ! $source->auto_renew_consent_at
                || $source->cancel_at_period_end
                || $source->provider_subscription_id !== null
                || ! $periodEnd
                || ! $periodEnd->gt($now)
                || $periodEnd->gt($now->copy()->addDay())
                || ! is_string($source->provider_authorization_code)
                || $source->provider_authorization_code === ''
                || ! is_string($source->billing_email)
                || $source->billing_email === ''
                || ! is_string($source->currency_code)
                || ! is_numeric($source->amount_minor)
                || ! in_array($source->provider, ['paystack', 'flutterwave'], true)
                || ! $this->gatewayResolver
                    ->forProvider($source->provider)
                    ->supportsAutomaticRenewalCurrency($source->currency_code)) {
                return null;
            }

            $dueSlot = $this->dueSlot($periodEnd, $now);
            if (! $dueSlot || $dueSlot->getTimestamp() !== $slot->getTimestamp()) {
                return null;
            }

            if ($source->renewalAttempts()->where('status', 'pending')->exists()
                || $source->upgradeAttempts()->where('status', 'pending')->exists()) {
                return null;
            }

            $reference = 'orgrenew_'.$source->id.'_'.$periodEnd->getTimestamp().'_'.$slot->getTimestamp();
            if ($source->renewalAttempts()->where('checkout_reference', $reference)->exists()) {
                return null;
            }

            return $source->renewalAttempts()->create([
                'organization_id' => $source->organization_id,
                'subscription_plan_id' => $source->subscription_plan_id,
                'subscription_plan_price_id' => $source->subscription_plan_price_id,
                'currency_code' => $source->currency_code,
                'amount_minor' => $source->amount_minor,
                'billing_email' => $source->billing_email,
                'provider' => $source->provider,
                'provider_authorization_code' => $source->provider_authorization_code,
                'checkout_reference' => $reference,
                'checkout_attempt' => 1,
                'auto_renew' => true,
                'auto_renew_consent_at' => $source->auto_renew_consent_at,
                'status' => 'pending',
            ]);
        });
    }

    private function dueSlot(Carbon $periodEnd, Carbon $now): ?Carbon
    {
        $firstAttemptAt = $periodEnd->copy()->subDay();
        $secondsSinceFirstAttempt = $now->getTimestamp() - $firstAttemptAt->getTimestamp();

        if ($secondsSinceFirstAttempt < 0) {
            return null;
        }

        $slot = $firstAttemptAt->copy()->addSeconds(
            intdiv($secondsSinceFirstAttempt, 4 * 60 * 60) * 4 * 60 * 60,
        );

        return $slot->lt($periodEnd) ? $slot : null;
    }
}
