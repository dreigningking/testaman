<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class TestSession extends Model
{
    use HasFactory;

    protected $fillable = [
        'session_code',
        'project_id',
        'test_path_id',
        'user_id',
        'test_profile_id',
        'current_page_id',
        'status',
        'started_at',
        'last_activity_at',
        'completed_at',
    ];

    public function project()
    {
        return $this->belongsTo(Project::class);
    }

    public function testPath()
    {
        return $this->belongsTo(TestPath::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function testProfile()
    {
        return $this->belongsTo(TestProfile::class);
    }

    public function currentPage()
    {
        return $this->belongsTo(Page::class, 'current_page_id');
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
