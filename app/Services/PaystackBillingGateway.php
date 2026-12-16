<?php

namespace App\Services;

use App\BillingGateway;
use App\Models\Organization;
use App\Models\OrganizationSubscription;
use App\Models\SubscriptionPlanPrice;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use RuntimeException;

class PaystackBillingGateway implements BillingGateway
{
    private const API_URL = 'https://api.paystack.co';

    public function createCheckoutSession(
        Organization $organization,
        OrganizationSubscription $subscription,
        string $billingEmail,
    ): string {
        $subscription->loadMissing(['price.currency', 'organization']);
        $price = $subscription->price;
        if (! $price) {
            throw new RuntimeException('A Paystack plan price is required before checkout.');
        }

        if ($subscription->checkout_url && $subscription->checkout_expires_at?->isFuture()) {
            return $subscription->checkout_url;
        }

        $currencyCode = $price->currency->currency_code;
        $reference = "orgsub_{$subscription->id}_{$subscription->checkout_attempt}";
        $payload = [
            'email' => $billingEmail,
            'amount' => $subscription->amount_minor ?? $price->amount_minor,
            'currency' => $currencyCode,
            'reference' => $reference,
            'callback_url' => route('organizations.subscription.show', $organization->id).'?checkout=return',
            'metadata' => [
                'organization_id' => $organization->id,
                'organization_subscription_id' => $subscription->id,
                'subscription_plan_price_id' => $price->id,
            ],
        ];

        if ($subscription->auto_renew_consent_at !== null) {
            $payload['channels'] = ['card'];
        }

        $response = $this->request()->post('/transaction/initialize', $payload)->throw()->json();

        $checkoutUrl = data_get($response, 'data.authorization_url');
        $checkoutReference = data_get($response, 'data.reference');
        if (! is_string($checkoutUrl) || ! is_string($checkoutReference)) {
            throw new RuntimeException('Paystack did not return a valid checkout authorization URL and reference.');
        }

        $subscription->update([
            'checkout_reference' => $checkoutReference,
            'checkout_url' => $checkoutUrl,
            'checkout_expires_at' => now()->addMinutes(30),
        ]);

        return $checkoutUrl;
    }

    public function chargeRenewal(OrganizationSubscription $subscription): ?string
    {
        if (! is_string($subscription->provider_authorization_code)
            || $subscription->provider_authorization_code === ''
            || ! is_string($subscription->billing_email)
            || $subscription->billing_email === ''
            || ! is_string($subscription->checkout_reference)
            || ! is_numeric($subscription->amount_minor)
            || ! is_string($subscription->currency_code)) {
            throw new RuntimeException('The Paystack renewal is missing its reusable authorization or billing details.');
        }

        if (! $this->supportsAutomaticRenewalCurrency($subscription->currency_code)) {
            throw new RuntimeException('Paystack does not support automatic renewal charges in this currency.');
        }

        $response = $this->request()->post('/transaction/charge_authorization', [
            'email' => $subscription->billing_email,
            'amount' => $subscription->amount_minor,
            'authorization_code' => $subscription->provider_authorization_code,
            'reference' => $subscription->checkout_reference,
            'currency' => $subscription->currency_code,
        ])->throw()->json();
        $transaction = data_get($response, 'data');

        if (data_get($response, 'status') !== true
            || ! is_array($transaction)
            || ($transaction['reference'] ?? null) !== $subscription->checkout_reference) {
            throw new RuntimeException('Paystack did not accept the automatic renewal charge.');
        }

        $transactionId = $transaction['id'] ?? null;

        return is_scalar($transactionId) ? (string) $transactionId : null;
    }

    public function supportsAutomaticRenewalCurrency(string $currencyCode): bool
    {
        return in_array(strtoupper($currencyCode), ['GHS', 'KES', 'NGN', 'USD', 'ZAR'], true);
    }

    /**
     * @return array<string, mixed>
     */
    public function verifyTransaction(string $reference): array
    {
        $response = $this->request()
            ->get('/transaction/verify/'.rawurlencode($reference))
            ->throw()
            ->json();
        $transaction = data_get($response, 'data');

        if (data_get($response, 'status') !== true || ! is_array($transaction)) {
            throw new RuntimeException('Paystack did not return valid transaction verification data.');
        }

        if (($transaction['reference'] ?? null) !== $reference) {
            throw new RuntimeException('Paystack returned a transaction that does not match the requested reference.');
        }

        return $transaction;
    }

    public function setAutoRenew(OrganizationSubscription $subscription, bool $autoRenew): void
    {
        if (! $subscription->provider_subscription_id || ! $subscription->provider_management_token) {
            throw new RuntimeException('Paystack has not provided the authorization needed to manage this subscription.');
        }

        $endpoint = $autoRenew ? '/subscription/enable' : '/subscription/disable';
        $this->request()->post($endpoint, [
            'code' => $subscription->provider_subscription_id,
            'token' => $subscription->provider_management_token,
        ])->throw();
    }

    public function changeSubscriptionPlan(
        OrganizationSubscription $subscription,
        SubscriptionPlanPrice $price,
    ): void {
        throw new RuntimeException('Changing a Paystack plan requires a new subscription checkout.');
    }

    public function createBillingPortalSession(Organization $organization): string
    {
        throw new RuntimeException('Paystack does not provide a hosted billing portal for this integration.');
    }

    public function verifyWebhook(string $payload, ?string $signatureHeader): array
    {
        $secret = config('services.paystack.webhook_secret');
        if (! is_string($secret) || $secret === '') {
            throw new RuntimeException('Paystack webhook verification is not configured.');
        }

        $expectedSignature = hash_hmac('sha512', $payload, $secret);
        if (! is_string($signatureHeader) || ! hash_equals($expectedSignature, $signatureHeader)) {
            throw new InvalidArgumentException('The Paystack webhook signature is invalid.');
        }

        try {
            $event = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new InvalidArgumentException('The Paystack webhook payload is invalid.', previous: $exception);
        }

        if (! is_array($event) || ! is_string($event['event'] ?? null) || ! is_array($event['data'] ?? null)) {
            throw new InvalidArgumentException('The Paystack webhook payload is invalid.');
        }

        return $event;
    }

    public function normalizeWebhook(array $event): ?array
    {
        $eventType = $event['event'] ?? null;
        $data = $event['data'] ?? null;
        if (! is_string($eventType) || ! is_array($data)) {
            return null;
        }

        $metadata = is_array($data['metadata'] ?? null) ? $data['metadata'] : [];
        $providerSubscriptionId = $data['subscription_code']
            ?? data_get($data, 'subscription.subscription_code')
            ?? null;
        $providerPlanId = data_get($data, 'plan.plan_code')
            ?? (is_string($data['plan'] ?? null) ? $data['plan'] : null);
        $eventSourceId = $data['id']
            ?? $data['reference']
            ?? $data['subscription_code']
            ?? $data['invoice_code']
            ?? null;
        if (! is_scalar($eventSourceId)) {
            return null;
        }

        $status = match ($eventType) {
            'charge.success', 'subscription.create', 'subscription.enable',
            'subscription.disable', 'subscription.not_renew' => 'active',
            'invoice.payment_failed' => 'past_due',
            default => null,
        };
        $autoRenew = match ($eventType) {
            'subscription.create', 'subscription.enable' => true,
            'subscription.disable', 'subscription.not_renew' => false,
            'charge.success' => is_string($providerSubscriptionId) ? true : null,
            default => null,
        };
        $periodEnd = $this->timestamp($data['next_payment_date'] ?? null);
        $amount = $data['amount'] ?? null;

        return [
            'id' => $eventType.':'.$eventSourceId,
            'type' => $eventType,
            'local_subscription_id' => $metadata['organization_subscription_id'] ?? null,
            'checkout_reference' => is_string($data['reference'] ?? null) ? $data['reference'] : null,
            'provider_subscription_id' => is_string($providerSubscriptionId) ? $providerSubscriptionId : null,
            'provider_customer_id' => data_get($data, 'customer.customer_code'),
            'billing_email' => is_string(data_get($data, 'customer.email'))
                ? data_get($data, 'customer.email')
                : null,
            'provider_authorization_code' => is_string(data_get($data, 'authorization.authorization_code'))
                ? data_get($data, 'authorization.authorization_code')
                : null,
            'provider_authorization_reusable' => data_get($data, 'authorization.reusable') === true,
            'provider_management_token' => data_get($data, 'email_token'),
            'provider_plan_id' => is_string($providerPlanId) ? $providerPlanId : null,
            'status' => $status,
            'period_start' => $this->timestamp($data['paid_at'] ?? null),
            'period_end' => $periodEnd,
            'auto_renew' => $autoRenew,
            'cancel_at_period_end' => $autoRenew === null ? null : ! $autoRenew,
            'currency_code' => is_string($data['currency'] ?? null) ? strtoupper($data['currency']) : null,
            'amount_minor' => is_numeric($amount) ? (int) $amount : null,
        ];
    }

    private function timestamp(mixed $value): ?int
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        $timestamp = strtotime($value);

        return $timestamp === false ? null : $timestamp;
    }

    private function request(): PendingRequest
    {
        $secret = config('services.paystack.secret');
        if (! is_string($secret) || $secret === '') {
            throw new RuntimeException('Paystack billing is not configured.');
        }

        return Http::baseUrl(self::API_URL)
            ->withToken($secret)
            ->acceptJson()
            ->asJson()
            ->connectTimeout(5)
            ->timeout(15);
    }
}
