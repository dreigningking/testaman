<?php

namespace App\Console\Commands;

use App\Mail\OrganizationSubscriptionExpiring;
use App\Models\OrganizationSubscription;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;

#[Signature('app:send-subscription-expiry-notices')]
#[Description('Expire ended subscriptions and notify organization billing managers')]
class SendSubscriptionExpiryNotices extends Command
{
    public function handle(): int
    {
        OrganizationSubscription::query()
            ->whereIn('status', ['active', 'past_due'])
            ->whereNotNull('current_period_end')
            ->where('current_period_end', '<=', now())
            ->update([
                'status' => 'expired',
                'expired_at' => now(),
                'updated_at' => now(),
            ]);

        $subscriptions = OrganizationSubscription::query()
            ->with(['organization.members.user', 'plan'])
            ->whereIn('status', ['active', 'past_due'])
            ->where('auto_renew', false)
            ->whereNull('expiry_notice_sent_at')
            ->whereBetween('current_period_end', [now(), now()->addDays(7)])
            ->get();

        foreach ($subscriptions as $subscription) {
            $recipients = $subscription->organization->members
                ->whereIn('role', ['ADMIN', 'FINANCE_MANAGER'])
                ->pluck('user')
                ->filter()
                ->unique('id');

            foreach ($recipients as $recipient) {
                Mail::to($recipient)->send(new OrganizationSubscriptionExpiring(
                    $subscription->organization,
                    $subscription,
                ));
            }

            if ($recipients->isNotEmpty()) {
                $subscription->update(['expiry_notice_sent_at' => now()]);
            }
        }

        return self::SUCCESS;
    }
}
