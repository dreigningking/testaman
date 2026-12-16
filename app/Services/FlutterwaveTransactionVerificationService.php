<?php

namespace App\Services;

use App\Models\OrganizationSubscription;
use RuntimeException;

class FlutterwaveTransactionVerificationService
{
    public function __construct(
        private readonly FlutterwaveBillingGateway $gateway,
        private readonly SubscriptionWebhookProcessor $processor,
    ) {}

    public function verify(OrganizationSubscription $subscription, ?string $transactionId = null): string
    {
        if ($subscription->provider !== 'flutterwave'
            || $subscription->status !== 'pending'
            || ! is_string($subscription->checkout_reference)
            || $subscription->checkout_reference === '') {
            throw new RuntimeException('Only a pending Flutterwave checkout with a reference can be verified.');
        }

        $reference = $subscription->checkout_reference;
        $transaction = $this->gateway->verifyTransaction(
            $reference,
            $transactionId,
            $subscription->created_at,
        );

        if ($transaction === null) {
            return 'pending';
        }

        $transactionStatus = $transaction['status'] ?? null;

        if (! is_string($transactionStatus)) {
            throw new RuntimeException('Flutterwave returned a transaction without a valid status.');
        }

        $transactionStatus = strtolower($transactionStatus);
        $status = match ($transactionStatus) {
            'successful' => 'active',
            'failed', 'cancelled', 'abandoned' => 'cancelled',
            'pending', 'new', 'ongoing' => 'pending',
            default => throw new RuntimeException('Flutterwave returned an unsupported transaction status.'),
        };

        if ($status === 'pending') {
            return 'pending';
        }

        $event = $this->gateway->normalizeWebhook([
            'event' => 'charge.completed',
            'data' => $transaction,
        ]);

        if (! is_array($event)) {
            throw new RuntimeException('Flutterwave returned incomplete transaction verification data.');
        }

        if ($status === 'active'
            && (! is_string($event['currency_code'] ?? null)
                || ! is_numeric($event['amount_minor'] ?? null))) {
            throw new RuntimeException('Flutterwave verification omitted the transaction currency or amount.');
        }

        $eventId = is_scalar($transaction['id'] ?? null)
            ? (string) $transaction['id']
            : $reference;

        $event['id'] = "verification:{$reference}:{$eventId}:{$transactionStatus}";
        $event['type'] = 'transaction.verify';
        $event['local_subscription_id'] = $subscription->id;
        $event['checkout_reference'] = $reference;
        $event['status'] = $status;

        $this->processor->process('flutterwave', $event);

        if ($subscription->fresh()->status === 'expired') {
            return 'expired';
        }

        return $status === 'active' ? 'success' : 'cancelled';
    }
}
