<?php

namespace App\Models;

use Database\Factories\TesterProfileFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TesterProfile extends Model
{
    /** @use HasFactory<TesterProfileFactory> */
    use HasFactory;

    protected $fillable = [
        'user_id',
        'name',
        'device_type',
        'operating_system',
        'browser',
        'screen_width',
        'screen_height',
        'language',
        'currency',
        'custom_parameters',
        'additional_information',
    ];

    protected function casts(): array
    {
        return [
            'screen_width' => 'integer',
            'screen_height' => 'integer',
            'custom_parameters' => 'array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function sessions(): HasMany
    {
        return $this->hasMany(TestSession::class, 'tester_profile_id');
    }

    public function applications(): HasMany
    {
        return $this->hasMany(ProjectTesterApplication::class, 'tester_profile_id');
    }
}
