<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SubscriptionPlan extends Model
{
    protected $fillable = [
        'name',
        'slug',
        'description',
        'project_limit',
        'member_limit',
        'is_free',
        'is_active',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'project_limit' => 'integer',
            'member_limit' => 'integer',
            'is_free' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function organizationSubscriptions(): HasMany
    {
        return $this->hasMany(OrganizationSubscription::class);
    }

    public function prices(): HasMany
    {
        return $this->hasMany(SubscriptionPlanPrice::class, 'subscription_plan_id');
    }
}
