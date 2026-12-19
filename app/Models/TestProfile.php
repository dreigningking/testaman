<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class TestProfile extends Model
{
    use HasFactory;

    protected $fillable = [
        'project_id',
        'user_id',
        'name',
        'device_type',
        'operating_system',
        'browser',
        'min_screen_width',
        'max_screen_width',
        'min_screen_height',
        'max_screen_height',
        'language',
        'currency',
        'custom_parameters',
        'test_credentials',
        'additional_information',
    ];

    protected $hidden = [
        'test_credentials',
    ];

    protected function casts(): array
    {
        return [
            'min_screen_width' => 'integer',
            'max_screen_width' => 'integer',
            'min_screen_height' => 'integer',
            'max_screen_height' => 'integer',
            'custom_parameters' => 'array',
            'test_credentials' => 'encrypted:array',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function project()
    {
        return $this->belongsTo(Project::class);
    }

    public function sessions()
    {
        return $this->hasMany(TestSession::class);
    }

    public function issues()
    {
        return $this->hasMany(Issue::class);
    }

    public function submissions()
    {
        return $this->hasMany(TestSubmission::class);
    }
}
