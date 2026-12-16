<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Hidden(['provider_subscription_id', 'provider_management_token', 'checkout_reference', 'checkout_url'])]
class OrganizationSubscription extends Model
{
    protected $fillable = [
        'organization_id',
        'subscription_plan_id',
        'subscription_plan_price_id',
        'currency_code',
        'amount_minor',
        'provider',
        'provider_subscription_id',
        'provider_management_token',
        'checkout_reference',
        'checkout_url',
        'checkout_expires_at',
        'checkout_attempt',
        'status',
        'current_period_start',
        'current_period_end',
        'auto_renew',
        'cancel_at_period_end',
        'canceled_at',
        'expired_at',
        'expiry_notice_sent_at',
    ];

    protected function casts(): array
    {
        return [
            'current_period_start' => 'datetime',
            'current_period_end' => 'datetime',
            'checkout_expires_at' => 'datetime',
            'provider_management_token' => 'encrypted',
            'amount_minor' => 'integer',
            'auto_renew' => 'boolean',
            'cancel_at_period_end' => 'boolean',
            'canceled_at' => 'datetime',
            'expired_at' => 'datetime',
            'expiry_notice_sent_at' => 'datetime',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPlan::class, 'subscription_plan_id');
    }

    public function price(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPlanPrice::class, 'subscription_plan_price_id');
    }

    public function isEntitled(): bool
    {
        if (! in_array($this->status, ['active', 'past_due'], true)) {
            return false;
        }

        return $this->current_period_end === null || $this->current_period_end->isFuture();
    }
}
