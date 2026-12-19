<?php

namespace App\Services;

use App\Models\Invitation;
use App\Models\Organization;
use Illuminate\Support\Facades\DB;

class OrganizationSeatService
{
    public function memberLimit(Organization $organization): int
    {
        $subscription = $organization->relationLoaded('currentSubscription')
            ? $organization->getRelation('currentSubscription')
            : $organization->currentSubscription()->with('plan')->first();

        if ($subscription && ! $subscription->relationLoaded('plan')) {
            $subscription->load('plan');
        }

        return $subscription?->isEntitled() ? $subscription->plan->member_limit : 0;
    }

    public function isFull(Organization $organization): bool
    {
        $memberCount = $organization->getAttribute('members_count') !== null
            ? (int) $organization->getAttribute('members_count')
            : $organization->members()->count();

        return $memberCount >= $this->memberLimit($organization);
    }

    public function invalidatePendingInvitations(Organization $organization): void
    {
        $organization->invitations()
            ->where('status', 'PENDING')
            ->update(['status' => 'INVALID']);

        $memberEmails = DB::table('organization_members')
            ->join('users', 'users.id', '=', 'organization_members.user_id')
            ->where('organization_members.organization_id', $organization->id)
            ->selectRaw('LOWER(users.email)');

        Invitation::query()
            ->whereIn('project_id', $organization->projects()->select('id'))
            ->where('status', 'PENDING')
            ->whereNotIn(DB::raw('LOWER(email)'), $memberEmails)
            ->update(['status' => 'INVALID']);
    }
}
