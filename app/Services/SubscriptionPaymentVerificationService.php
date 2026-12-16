<?php

namespace App\Services;

use App\Models\OrganizationSubscription;
use RuntimeException;

class SubscriptionPaymentVerificationService
{
    public function __construct(
        private readonly PaystackTransactionVerificationService $paystack,
        private readonly FlutterwaveTransactionVerificationService $flutterwave,
    ) {}

    public function verify(OrganizationSubscription $subscription, ?string $transactionId = null): string
    {
        return match ($subscription->provider) {
            'paystack' => $this->paystack->verify($subscription),
            'flutterwave' => $this->flutterwave->verify($subscription, $transactionId),
            default => throw new RuntimeException('The subscription payment provider cannot be verified.'),
        };
    }
}
