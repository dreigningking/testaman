<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class TestSubmission extends Model
{
    use HasFactory;

    protected $fillable = [
        'organization_id',
        'project_id',
        'test_session_id',
        'user_id',
        'test_profile_id',
        'test_path_id',
        'page_id',
        'section_id',
        'feedback',
        'tag',
        'review_status',
        'processing_status',
        'processing_error',
        'reviewed_by_id',
        'reviewed_at',
        'detected_screen_width',
        'detected_screen_height',
        'submitted_at',
    ];

    protected function casts(): array
    {
        return [
            'submitted_at' => 'datetime',
            'reviewed_at' => 'datetime',
            'detected_screen_width' => 'integer',
            'detected_screen_height' => 'integer',
        ];
    }

    public function organization()
    {
        return $this->belongsTo(Organization::class);
    }

    public function project()
    {
        return $this->belongsTo(Project::class);
    }

    public function testSession()
    {
        return $this->belongsTo(TestSession::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function testProfile()
    {
        return $this->belongsTo(TestProfile::class);
    }

    public function testPath()
    {
        return $this->belongsTo(TestPath::class);
    }

    public function page()
    {
        return $this->belongsTo(Page::class);
    }

    public function section()
    {
        return $this->belongsTo(Section::class);
    }

    public function attachments()
    {
        return $this->hasMany(TestSubmissionAttachment::class);
    }

    public function comments()
    {
        return $this->hasMany(TestSubmissionComment::class)->orderBy('created_at', 'asc');
    }

    public function reviewedBy()
    {
        return $this->belongsTo(User::class, 'reviewed_by_id');
    }

    public function issues()
    {
        return $this->hasMany(Issue::class);
    }
}
