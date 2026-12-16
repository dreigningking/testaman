<?php

namespace App\Console\Commands;

use App\Models\OrganizationSubscription;
use App\Notifications\OrganizationSubscriptionExpiring;
use App\Services\SubscriptionExpiryService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Notification;

#[Signature('app:send-subscription-expiry-notices')]
#[Description('Expire ended subscriptions and notify organization billing managers')]
class SendSubscriptionExpiryNotices extends Command
{
    public function handle(SubscriptionExpiryService $expiryService): int
    {
        $expiryService->synchronizeDueSubscriptions();

        $subscriptions = OrganizationSubscription::query()
            ->with(['organization.billingManagers.user', 'plan'])
            ->whereIn('status', ['active', 'past_due'])
            ->whereNull('expiry_notice_sent_at')
            ->whereBetween('current_period_end', [
                now()->addDays(3)->subMinute(),
                now()->addDays(3),
            ])
            ->get();

        foreach ($subscriptions as $subscription) {
            $recipients = $subscription->organization->billingManagers
                ->pluck('user')
                ->filter()
                ->unique('id');

            if ($recipients->isNotEmpty()) {
                Notification::send(
                    $recipients,
                    (new OrganizationSubscriptionExpiring($subscription))->afterCommit(),
                );
                $subscription->update(['expiry_notice_sent_at' => now()]);
            }
        }

        return self::SUCCESS;
    }
}
