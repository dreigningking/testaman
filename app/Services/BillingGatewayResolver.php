<?php

namespace App\Services;

use App\BillingGateway;
use App\Models\Currency;
use InvalidArgumentException;

class BillingGatewayResolver
{
    public function __construct(
        private readonly PaystackBillingGateway $paystack,
        private readonly FlutterwaveBillingGateway $flutterwave,
    ) {}

    public function forCurrency(Currency $currency): BillingGateway
    {
        return $this->forProvider($currency->payment_gateway);
    }

    public function forProvider(string $provider): BillingGateway
    {
        return match ($provider) {
            'paystack' => $this->paystack,
            'flutterwave' => $this->flutterwave,
            default => throw new InvalidArgumentException("Unsupported billing provider [{$provider}]."),
        };
    }
}
