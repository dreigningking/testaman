<?php

namespace App\Http\Controllers;

use App\Services\BillingGatewayResolver;
use App\Services\SubscriptionWebhookProcessor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class PaymentWebhookController extends Controller
{
    public function __invoke(
        Request $request,
        string $provider,
        BillingGatewayResolver $resolver,
        SubscriptionWebhookProcessor $processor,
    ): JsonResponse {
        $gateway = $resolver->forProvider($provider);
        $signatureHeader = match ($provider) {
            'paystack' => $request->header('x-paystack-signature'),
            'flutterwave' => $request->header('verif-hash'),
            default => null,
        };

        try {
            $event = $gateway->verifyWebhook($request->getContent(), $signatureHeader);
        } catch (InvalidArgumentException $exception) {
            abort(400, $exception->getMessage());
        }

        $normalizedEvent = $gateway->normalizeWebhook($event);
        if ($normalizedEvent !== null) {
            $processor->process($provider, $normalizedEvent);
        }

        return response()->json(['received' => true]);
    }
}
