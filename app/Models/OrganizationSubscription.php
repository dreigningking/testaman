<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Hidden([
    'provider_subscription_id',
    'provider_management_token',
    'provider_authorization_code',
    'billing_email',
    'last_renewal_reference',
    'checkout_reference',
    'checkout_url',
])]
class OrganizationSubscription extends Model
{
    protected $fillable = [
        'organization_id',
        'subscription_plan_id',
        'subscription_plan_price_id',
        'currency_code',
        'amount_minor',
        'billing_email',
        'provider',
        'provider_subscription_id',
        'provider_management_token',
        'provider_authorization_code',
        'checkout_reference',
        'checkout_url',
        'checkout_expires_at',
        'checkout_attempt',
        'auto_renew_consent_at',
        'renewal_for_subscription_id',
        'upgrade_from_subscription_id',
        'renewal_notice_sent_at',
        'last_renewal_reference',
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
            'provider_authorization_code' => 'encrypted',
            'amount_minor' => 'integer',
            'auto_renew' => 'boolean',
            'cancel_at_period_end' => 'boolean',
            'auto_renew_consent_at' => 'datetime',
            'renewal_notice_sent_at' => 'datetime',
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

    public function renewalSource(): BelongsTo
    {
        return $this->belongsTo(self::class, 'renewal_for_subscription_id');
    }

    public function renewalAttempts(): HasMany
    {
        return $this->hasMany(self::class, 'renewal_for_subscription_id');
    }

    public function upgradeSource(): BelongsTo
    {
        return $this->belongsTo(self::class, 'upgrade_from_subscription_id');
    }

    public function upgradeAttempts(): HasMany
    {
        return $this->hasMany(self::class, 'upgrade_from_subscription_id');
    }

    public function isEntitled(): bool
    {
        if (! in_array($this->status, ['active', 'past_due'], true)) {
            return false;
        }

        return $this->current_period_end === null || $this->current_period_end->isFuture();
    }
}
