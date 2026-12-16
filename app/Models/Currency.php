<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Currency extends Model
{
    use HasFactory;

    protected $fillable = [
        'currency_code',
        'currency_name',
        'currency_symbol',
        'minor_unit_exponent',
        'payment_gateway',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'minor_unit_exponent' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function countries(): HasMany
    {
        return $this->hasMany(Country::class, 'currency_id');
    }

    public function billingCountries(): HasMany
    {
        return $this->hasMany(Country::class, 'billing_currency_id');
    }

    public function planPrices(): HasMany
    {
        return $this->hasMany(SubscriptionPlanPrice::class);
    }
}
