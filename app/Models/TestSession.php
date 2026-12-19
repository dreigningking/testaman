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
        'tester_profile_id',
        'detected_screen_width',
        'detected_screen_height',
        'current_page_id',
        'status',
        'started_at',
        'last_activity_at',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'detected_screen_width' => 'integer',
            'detected_screen_height' => 'integer',
            'started_at' => 'datetime',
            'last_activity_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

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

    public function testerProfile()
    {
        return $this->belongsTo(TesterProfile::class, 'tester_profile_id');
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
