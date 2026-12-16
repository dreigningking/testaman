<?php

namespace App\Services;

use App\BillingGateway;
use App\Models\Currency;
use App\Models\Organization;
use App\Models\OrganizationSubscription;
use App\Models\SubscriptionPlanPrice;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use RuntimeException;

class FlutterwaveBillingGateway implements BillingGateway
{
    private const API_URL = 'https://api.flutterwave.com/v3';

    public function createCheckoutSession(
        Organization $organization,
        OrganizationSubscription $subscription,
        string $billingEmail,
    ): string {
        $subscription->loadMissing(['price.currency', 'organization']);
        $price = $subscription->price;
        if (! $price) {
            throw new RuntimeException('A Flutterwave plan price is required before checkout.');
        }

        if ($subscription->checkout_url && $subscription->checkout_expires_at?->isFuture()) {
            return $subscription->checkout_url;
        }

        $currency = $price->currency;
        $amountMinor = $subscription->amount_minor ?? $price->amount_minor;
        $reference = "orgsub_{$subscription->id}_{$subscription->checkout_attempt}";
        $payload = [
            'tx_ref' => $reference,
            'amount' => $this->majorAmount($amountMinor, $currency->minor_unit_exponent),
            'currency' => $currency->currency_code,
            'redirect_url' => route('organizations.subscription.show', $organization->id).'?checkout=return',
            'customer' => [
                'email' => $billingEmail,
                'name' => $organization->name,
            ],
            'meta' => [
                'organization_id' => $organization->id,
                'organization_subscription_id' => $subscription->id,
                'subscription_plan_price_id' => $price->id,
            ],
        ];

        if ($subscription->auto_renew_consent_at !== null) {
            $payload['payment_options'] = 'card';
        }

        $response = $this->request()->post('/payments', $payload)->throw()->json();

        $checkoutUrl = data_get($response, 'data.link');
        if (! is_string($checkoutUrl)) {
            throw new RuntimeException('Flutterwave did not return a valid checkout link.');
        }

        $subscription->update([
            'checkout_reference' => $reference,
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
            || $subscription->checkout_reference === ''
            || ! is_numeric($subscription->amount_minor)
            || ! is_string($subscription->currency_code)) {
            throw new RuntimeException('The Flutterwave renewal is missing its reusable token or billing details.');
        }

        $subscription->loadMissing('organization.country');
        $countryCode = $subscription->organization?->country?->code;
        if (! is_string($countryCode) || $countryCode === '') {
            throw new RuntimeException('The Flutterwave renewal is missing its billing country.');
        }

        $currency = Currency::query()
            ->where('currency_code', strtoupper($subscription->currency_code))
            ->first();
        if (! $currency) {
            throw new RuntimeException('The Flutterwave renewal currency is not configured.');
        }

        $response = $this->request()->post('/tokenized-charges', [
            'token' => $subscription->provider_authorization_code,
            'currency' => strtoupper($subscription->currency_code),
            'country' => $countryCode,
            'amount' => $this->majorAmount((int) $subscription->amount_minor, $currency->minor_unit_exponent),
            'email' => $subscription->billing_email,
            'tx_ref' => $subscription->checkout_reference,
            'narration' => 'Organization subscription renewal',
        ])->throw()->json();
        $transaction = data_get($response, 'data');

        if (data_get($response, 'status') !== 'success'
            || ! is_array($transaction)
            || ($transaction['tx_ref'] ?? null) !== $subscription->checkout_reference) {
            throw new RuntimeException('Flutterwave did not accept the automatic renewal charge.');
        }

        $transactionId = $transaction['id'] ?? null;

        return is_scalar($transactionId) ? (string) $transactionId : null;
    }

    public function supportsAutomaticRenewalCurrency(string $currencyCode): bool
    {
        return in_array(strtoupper($currencyCode), [
            'CAD',
            'COP',
            'EGP',
            'EUR',
            'GBP',
            'INR',
            'RWF',
            'SLL',
            'TZS',
            'UGX',
            'XAF',
            'ZMW',
        ], true);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function verifyTransaction(
        string $reference,
        ?string $transactionId = null,
        ?Carbon $checkoutStartedAt = null,
    ): ?array {
        if ($transactionId === null) {
            $response = $this->request()
                ->get('/transactions', [
                    'from' => ($checkoutStartedAt ?? now())->copy()->subDay()->toDateString(),
                    'to' => now()->addDay()->toDateString(),
                    'tx_ref' => $reference,
                ])
                ->throw()
                ->json();
            $transactions = data_get($response, 'data');

            if (data_get($response, 'status') !== 'success' || ! is_array($transactions)) {
                throw new RuntimeException('Flutterwave did not return valid transaction search data.');
            }

            $matches = array_values(array_filter(
                $transactions,
                fn (mixed $transaction): bool => is_array($transaction)
                    && ($transaction['tx_ref'] ?? null) === $reference,
            ));

            if ($matches === []) {
                return null;
            }

            if (count($matches) !== 1) {
                throw new RuntimeException('Flutterwave returned multiple transactions for the checkout reference.');
            }

            $transactionId = is_scalar($matches[0]['id'] ?? null)
                ? (string) $matches[0]['id']
                : null;
        }

        if (! is_string($transactionId) || ! ctype_digit($transactionId)) {
            throw new RuntimeException('Flutterwave did not return a valid transaction identifier.');
        }

        $response = $this->request()
            ->get('/transactions/'.rawurlencode($transactionId).'/verify')
            ->throw()
            ->json();
        $transaction = data_get($response, 'data');

        if (data_get($response, 'status') !== 'success' || ! is_array($transaction)) {
            throw new RuntimeException('Flutterwave did not return valid transaction verification data.');
        }

        if (($transaction['tx_ref'] ?? null) !== $reference
            || ! is_scalar($transaction['id'] ?? null)
            || (string) $transaction['id'] !== $transactionId) {
            throw new RuntimeException('Flutterwave returned a transaction that does not match the requested checkout.');
        }

        return $transaction;
    }

    public function setAutoRenew(OrganizationSubscription $subscription, bool $autoRenew): void
    {
        if (! $subscription->provider_subscription_id) {
            throw new RuntimeException('Flutterwave has not provided a subscription identifier for this organization.');
        }

        $action = $autoRenew ? 'activate' : 'cancel';
        $this->request()->put(
            '/subscriptions/'.rawurlencode($subscription->provider_subscription_id).'/'.$action,
        )->throw();
    }

    public function changeSubscriptionPlan(
        OrganizationSubscription $subscription,
        SubscriptionPlanPrice $price,
    ): void {
        throw new RuntimeException('Changing a Flutterwave plan requires a new subscription checkout.');
    }

    public function createBillingPortalSession(Organization $organization): string
    {
        throw new RuntimeException('Flutterwave does not provide a hosted billing portal for this integration.');
    }

    public function verifyWebhook(string $payload, ?string $signatureHeader): array
    {
        $secretHash = config('services.flutterwave.webhook_secret');
        if (! is_string($secretHash) || $secretHash === '') {
            throw new RuntimeException('Flutterwave webhook verification is not configured.');
        }

        if (! is_string($signatureHeader) || ! hash_equals($secretHash, $signatureHeader)) {
            throw new InvalidArgumentException('The Flutterwave webhook signature is invalid.');
        }

        try {
            $event = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new InvalidArgumentException('The Flutterwave webhook payload is invalid.', previous: $exception);
        }

        if (! is_array($event) || ! is_string($event['event'] ?? null) || ! is_array($event['data'] ?? null)) {
            throw new InvalidArgumentException('The Flutterwave webhook payload is invalid.');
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

        $metadata = is_array($data['meta'] ?? null) ? $data['meta'] : [];
        $eventSourceId = $data['id'] ?? $data['tx_ref'] ?? data_get($data, 'subscription.id');
        if (! is_scalar($eventSourceId)) {
            return null;
        }

        $paymentStatus = strtolower((string) ($data['status'] ?? ''));
        $status = match (true) {
            $eventType === 'subscription.cancelled' => 'active',
            $eventType === 'charge.completed' && $paymentStatus === 'successful' => 'active',
            $eventType === 'charge.completed' && $paymentStatus === 'failed' => 'past_due',
            default => null,
        };
        $periodStart = $this->timestamp($data['created_at'] ?? null);
        $currencyCode = is_string($data['currency'] ?? null) ? strtoupper($data['currency']) : null;
        $currency = $currencyCode
            ? Currency::query()->where('currency_code', $currencyCode)->first()
            : null;

        return [
            'id' => $eventType.':'.$eventSourceId,
            'type' => $eventType,
            'local_subscription_id' => $metadata['organization_subscription_id'] ?? null,
            'checkout_reference' => is_string($data['tx_ref'] ?? null) ? $data['tx_ref'] : null,
            'provider_subscription_id' => data_get($data, 'subscription.id')
                ?? $data['subscription_id']
                ?? null,
            'provider_customer_id' => is_scalar(data_get($data, 'customer.id'))
                ? (string) data_get($data, 'customer.id')
                : null,
            'billing_email' => is_string(data_get($data, 'customer.email'))
                ? data_get($data, 'customer.email')
                : null,
            'provider_authorization_code' => is_string(data_get($data, 'card.token'))
                ? data_get($data, 'card.token')
                : null,
            'provider_authorization_reusable' => is_string(data_get($data, 'card.token')),
            'provider_management_token' => null,
            'provider_plan_id' => is_scalar($data['payment_plan'] ?? null)
                ? (string) $data['payment_plan']
                : null,
            'status' => $status,
            'period_start' => $periodStart,
            'period_end' => null,
            'auto_renew' => $eventType === 'subscription.cancelled' ? false : null,
            'cancel_at_period_end' => $eventType === 'subscription.cancelled' ? true : null,
            'currency_code' => $currencyCode,
            'amount_minor' => $currency
                ? $this->minorAmount($data['amount'] ?? null, $currency->minor_unit_exponent)
                : null,
        ];
    }

    private function majorAmount(int $amountMinor, int $exponent): string
    {
        if ($exponent === 0) {
            return (string) $amountMinor;
        }

        $base = 10 ** $exponent;
        $major = intdiv($amountMinor, $base);
        $fraction = str_pad((string) ($amountMinor % $base), $exponent, '0', STR_PAD_LEFT);

        return $major.'.'.$fraction;
    }

    private function minorAmount(mixed $amount, int $exponent): ?int
    {
        if (! is_numeric($amount)) {
            return null;
        }

        $amountString = (string) $amount;
        if (! preg_match('/^(?<whole>\d+)(?:\.(?<fraction>\d+))?$/', $amountString, $matches)) {
            return null;
        }

        $fraction = rtrim($matches['fraction'] ?? '', '0');
        if (strlen($fraction) > $exponent) {
            return null;
        }

        $minorUnits = ltrim($matches['whole'].str_pad($fraction, $exponent, '0'), '0') ?: '0';
        if (strlen($minorUnits) > 18) {
            return null;
        }

        return (int) $minorUnits;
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
        $secret = config('services.flutterwave.secret');
        if (! is_string($secret) || $secret === '') {
            throw new RuntimeException('Flutterwave billing is not configured.');
        }

        return Http::baseUrl(self::API_URL)
            ->withToken($secret)
            ->acceptJson()
            ->asJson()
            ->connectTimeout(5)
            ->timeout(15);
    }
}
