<?php

namespace App\Console\Commands;

use App\Models\OrganizationSubscription;
use App\Services\SubscriptionPaymentVerificationService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Support\Facades\Log;
use RuntimeException;

#[Signature('app:verify-pending-subscriptions')]
#[Description('Verify pending organization subscription checkouts that are at least 15 minutes old')]
class VerifyPendingSubscriptions extends Command
{
    public function handle(SubscriptionPaymentVerificationService $verifier): int
    {
        $failures = 0;
        $cutoff = now()->subMinutes(15);

        OrganizationSubscription::query()
            ->whereIn('provider', ['paystack', 'flutterwave'])
            ->where('status', 'pending')
            ->whereNotNull('checkout_reference')
            ->where('updated_at', '<=', $cutoff)
            ->orderBy('id')
            ->lazyById(100)
            ->each(function (OrganizationSubscription $subscription) use ($verifier, &$failures): void {
                try {
                    $outcome = $verifier->verify($subscription);

                    if ($outcome === 'pending'
                        && $subscription->checkout_expires_at !== null
                        && $subscription->checkout_expires_at->copy()->addMinutes(30)->isPast()) {
                        $subscription->update([
                            'status' => 'cancelled',
                            'auto_renew' => false,
                            'canceled_at' => now(),
                        ]);
                    }
                } catch (HttpClientException|RuntimeException $exception) {
                    $failures++;
                    Log::warning('Pending subscription checkout could not be verified.', [
                        'organization_id' => $subscription->organization_id,
                        'subscription_id' => $subscription->id,
                        'exception' => $exception::class,
                    ]);
                }
            });

        if ($failures > 0) {
            $this->error("{$failures} pending subscription checkout(s) could not be verified; see the application log.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
