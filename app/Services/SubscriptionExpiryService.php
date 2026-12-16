<?php

namespace App\Services;

use App\Models\Organization;
use App\Models\OrganizationSubscription;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class SubscriptionExpiryService
{
    public function synchronizeOrganization(Organization $organization): void
    {
        DB::transaction(function () use ($organization): void {
            $lockedOrganization = Organization::query()
                ->whereKey($organization->id)
                ->lockForUpdate()
                ->firstOrFail();
            $now = now();

            $lockedOrganization->subscriptions()
                ->where('provider', '!=', 'free')
                ->whereIn('status', ['active', 'past_due'])
                ->whereNotNull('current_period_end')
                ->where('current_period_end', '<=', $now)
                ->lockForUpdate()
                ->get()
                ->each(fn (OrganizationSubscription $subscription) => $subscription->update([
                    'status' => 'expired',
                    'expired_at' => $subscription->current_period_end,
                ]));

            $hasExpiredPaidSubscription = $lockedOrganization->subscriptions()
                ->where('provider', '!=', 'free')
                ->where('status', 'expired')
                ->whereNotNull('current_period_end')
                ->where('current_period_end', '<=', $now)
                ->exists();

            if (! $hasExpiredPaidSubscription) {
                return;
            }

            $hasActivePaidSubscription = $lockedOrganization->subscriptions()
                ->where('provider', '!=', 'free')
                ->whereIn('status', ['active', 'past_due'])
                ->where(function ($query) use ($now): void {
                    $query->whereNull('current_period_end')
                        ->orWhere('current_period_end', '>', $now);
                })
                ->exists();

            if ($hasActivePaidSubscription) {
                return;
            }

            $creator = User::query()
                ->whereKey($lockedOrganization->created_by_id)
                ->lockForUpdate()
                ->first();

            if (! $creator?->free_organization_claimed_at) {
                return;
            }

            $freeSubscription = $lockedOrganization->subscriptions()
                ->where('provider', 'free')
                ->whereHas('plan', fn ($query) => $query->where('is_free', true))
                ->lockForUpdate()
                ->first();

            if (! $freeSubscription || $freeSubscription->status === 'active') {
                return;
            }

            $anotherFreeOrganizationIsActive = OrganizationSubscription::query()
                ->where('provider', 'free')
                ->where('status', 'active')
                ->where('organization_id', '!=', $lockedOrganization->id)
                ->whereHas('organization', fn ($query) => $query->where('created_by_id', $creator->id))
                ->exists();

            if ($anotherFreeOrganizationIsActive) {
                return;
            }

            $freeSubscription->update([
                'status' => 'active',
                'current_period_start' => $now,
                'current_period_end' => null,
                'auto_renew' => false,
                'cancel_at_period_end' => false,
                'canceled_at' => null,
                'expired_at' => null,
                'expiry_notice_sent_at' => null,
            ]);
        });
    }

    public function synchronizeDueSubscriptions(): int
    {
        $now = now();
        $organizationIds = OrganizationSubscription::query()
            ->where('provider', '!=', 'free')
            ->whereIn('status', ['active', 'past_due'])
            ->whereNotNull('current_period_end')
            ->where('current_period_end', '<=', $now)
            ->pluck('organization_id')
            ->merge(
                OrganizationSubscription::query()
                    ->where('provider', '!=', 'free')
                    ->where('status', 'expired')
                    ->whereNotNull('current_period_end')
                    ->where('current_period_end', '<=', $now)
                    ->whereHas('organization', fn ($query) => $query
                        ->whereHas('creator', fn ($creator) => $creator->whereNotNull('free_organization_claimed_at'))
                        ->whereHas('subscriptions', fn ($subscription) => $subscription
                            ->where('provider', 'free')
                            ->where('status', '!=', 'active')
                            ->whereHas('plan', fn ($plan) => $plan->where('is_free', true))))
                    ->pluck('organization_id'),
            )
            ->unique()
            ->values();

        foreach ($organizationIds as $organizationId) {
            $organization = Organization::query()->find($organizationId);
            if ($organization) {
                $this->synchronizeOrganization($organization);
            }
        }

        return $organizationIds->count();
    }
}
