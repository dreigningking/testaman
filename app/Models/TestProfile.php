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
        'device_type',
        'operating_system',
        'browser',
        'language',
        'currency',
        'additional_information',
    ];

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
