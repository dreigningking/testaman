<?php

namespace App\Services;

use App\Models\OrganizationSubscription;
use RuntimeException;

class PaystackTransactionVerificationService
{
    public function __construct(
        private readonly PaystackBillingGateway $gateway,
        private readonly SubscriptionWebhookProcessor $processor,
    ) {}

    public function verify(OrganizationSubscription $subscription): string
    {
        if ($subscription->provider !== 'paystack'
            || $subscription->status !== 'pending'
            || ! is_string($subscription->checkout_reference)
            || $subscription->checkout_reference === '') {
            throw new RuntimeException('Only a pending Paystack checkout with a reference can be verified.');
        }

        $reference = $subscription->checkout_reference;
        $transaction = $this->gateway->verifyTransaction($reference);
        $transactionStatus = $transaction['status'] ?? null;

        if (! is_string($transactionStatus)
            || ! in_array($transactionStatus, ['success', 'failed', 'abandoned', 'pending'], true)) {
            throw new RuntimeException('Paystack returned an unsupported transaction status.');
        }

        if ($transactionStatus === 'pending') {
            return 'pending';
        }

        $currencyCode = $transaction['currency'] ?? null;
        $amountMinor = $transaction['amount'] ?? null;

        if ($transactionStatus === 'success') {
            if (! is_string($currencyCode) || ! is_numeric($amountMinor)) {
                throw new RuntimeException('Paystack verification omitted the transaction currency or amount.');
            }

            if (strtoupper($subscription->currency_code ?? '') !== strtoupper($currencyCode)
                || (int) $subscription->amount_minor !== (int) $amountMinor) {
                throw new RuntimeException('The verified Paystack payment does not match the subscription amount and currency.');
            }
        }

        $status = $transactionStatus === 'success' ? 'active' : 'cancelled';
        $subscriptionCode = $transaction['subscription_code']
            ?? data_get($transaction, 'subscription.subscription_code');
        $autoRenew = $status === 'cancelled'
            ? false
            : (is_string($subscriptionCode) ? true : null);
        $transactionId = is_scalar($transaction['id'] ?? null)
            ? (string) $transaction['id']
            : $reference;
        $providerPlanId = data_get($transaction, 'plan_object.plan_code')
            ?? data_get($transaction, 'plan.plan_code');
        $customerCode = data_get($transaction, 'customer.customer_code');
        $managementToken = $transaction['email_token'] ?? null;

        $this->processor->process('paystack', [
            'id' => "verification:{$reference}:{$transactionId}:{$transactionStatus}",
            'type' => 'transaction.verify',
            'local_subscription_id' => $subscription->id,
            'checkout_reference' => $reference,
            'provider_subscription_id' => is_scalar($subscriptionCode) ? (string) $subscriptionCode : null,
            'provider_customer_id' => is_scalar($customerCode) ? (string) $customerCode : null,
            'billing_email' => is_string(data_get($transaction, 'customer.email'))
                ? data_get($transaction, 'customer.email')
                : null,
            'provider_authorization_code' => is_string(data_get($transaction, 'authorization.authorization_code'))
                ? data_get($transaction, 'authorization.authorization_code')
                : null,
            'provider_authorization_reusable' => data_get($transaction, 'authorization.reusable') === true,
            'provider_management_token' => is_string($managementToken) ? $managementToken : null,
            'provider_plan_id' => is_scalar($providerPlanId) ? (string) $providerPlanId : null,
            'status' => $status,
            'period_start' => $this->timestamp($transaction['paid_at'] ?? null),
            'period_end' => $this->timestamp($transaction['next_payment_date'] ?? null),
            'auto_renew' => $autoRenew,
            'cancel_at_period_end' => false,
            'currency_code' => is_string($currencyCode) ? strtoupper($currencyCode) : null,
            'amount_minor' => is_numeric($amountMinor) ? (int) $amountMinor : null,
        ]);

        if ($subscription->fresh()->status === 'expired') {
            return 'expired';
        }

        return $status === 'active' ? 'success' : 'cancelled';
    }

    private function timestamp(mixed $value): ?int
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        $timestamp = strtotime($value);

        return $timestamp === false ? null : $timestamp;
    }
}
