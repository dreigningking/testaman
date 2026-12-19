<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Organization extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'logo',
        'created_by_id',
        'country_id',
    ];

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_id');
    }

    public function country(): BelongsTo
    {
        return $this->belongsTo(Country::class);
    }

    public function members(): HasMany
    {
        return $this->hasMany(OrganizationMember::class);
    }

    public function billingManagers(): HasMany
    {
        return $this->members()->whereIn('role', ['ADMIN', 'FINANCE_MANAGER']);
    }

    public function invitations(): HasMany
    {
        return $this->hasMany(OrganizationInvitation::class);
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'organization_members')
            ->withPivot('role', 'joined_at')
            ->withTimestamps();
    }

    public function projects(): HasMany
    {
        return $this->hasMany(Project::class);
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(OrganizationSubscription::class);
    }

    public function billingCustomers(): HasMany
    {
        return $this->hasMany(OrganizationBillingCustomer::class);
    }

    public function currentSubscription(): HasOne
    {
        return $this->hasOne(OrganizationSubscription::class)
            ->ofMany(
                ['id' => 'MAX'],
                fn (Builder $query) => $query->whereIn('status', ['active', 'past_due']),
            );
    }

    public function latestSubscription(): HasOne
    {
        return $this->hasOne(OrganizationSubscription::class)->latestOfMany();
    }

    public function hasActiveSubscription(): bool
    {
        $subscription = $this->resolveCurrentSubscription();

        if (! $subscription?->isEntitled()) {
            return false;
        }

        return ! $subscription->plan->is_free || ! $this->exceedsPlanLimits($subscription->plan);
    }

    public function isInSubscriptionRecovery(): bool
    {
        $subscription = $this->resolveCurrentSubscription();

        if ($subscription) {
            if ($subscription->plan->is_free) {
                return $this->exceedsPlanLimits($subscription->plan);
            }

            return ! $subscription->isEntitled();
        }

        $latestSubscription = $this->relationLoaded('latestSubscription')
            ? $this->latestSubscription?->loadMissing('plan')
            : $this->latestSubscription()->with('plan')->first();

        return $latestSubscription !== null
            && $latestSubscription->provider !== 'free'
            && in_array($latestSubscription->status, ['expired', 'cancelled'], true);
    }

    private function resolveCurrentSubscription(): ?OrganizationSubscription
    {
        if ($this->relationLoaded('currentSubscription')) {
            return $this->currentSubscription?->loadMissing('plan');
        }

        return $this->currentSubscription()
            ->with('plan')
            ->first();
    }

    private function exceedsPlanLimits(SubscriptionPlan $plan): bool
    {
        $projectsCount = $this->getAttribute('projects_count') ?? $this->projects()->count();
        $membersCount = $this->getAttribute('members_count') ?? $this->members()->count();

        return $projectsCount > $plan->project_limit
            || $membersCount > $plan->member_limit;
    }
}
