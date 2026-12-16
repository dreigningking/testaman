<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Country extends Model
{
    use HasFactory;

    protected $fillable = [
        'code',
        'name',
        'slug',
        'flag',
        'phone_code',
        'currency',
        'currency_name',
        'currency_symbol',
        'currency_id',
        'billing_currency_id',
        'language_code',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    public function defaultCurrency(): BelongsTo
    {
        return $this->belongsTo(Currency::class, 'currency_id');
    }

    public function billingCurrency(): BelongsTo
    {
        return $this->belongsTo(Currency::class, 'billing_currency_id');
    }

    public function organizations(): HasMany
    {
        return $this->hasMany(Organization::class);
    }
}
