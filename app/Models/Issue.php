<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Issue extends Model
{
    use HasFactory;

    protected $fillable = [
        'issue_code',
        'project_id',
        'test_session_id',
        'test_submission_id',
        'reported_by_id',
        'assigned_to_id',
        'page_id',
        'section_id',
        'test_profile_id',
        'title',
        'description',
        'status',
        'resolved_at',
    ];

    protected function casts(): array
    {
        return [
            'resolved_at' => 'datetime',
        ];
    }

    public function project()
    {
        return $this->belongsTo(Project::class);
    }

    public function testSession()
    {
        return $this->belongsTo(TestSession::class);
    }

    public function testSubmission()
    {
        return $this->belongsTo(TestSubmission::class);
    }

    public function reportedBy()
    {
        return $this->belongsTo(User::class, 'reported_by_id');
    }

    public function assignedTo()
    {
        return $this->belongsTo(User::class, 'assigned_to_id');
    }

    public function page()
    {
        return $this->belongsTo(Page::class);
    }

    public function section()
    {
        return $this->belongsTo(Section::class);
    }

    public function testProfile()
    {
        return $this->belongsTo(TestProfile::class);
    }

    public function attachments()
    {
        return $this->hasMany(IssueAttachment::class);
    }

    public function history()
    {
        return $this->hasMany(IssueHistory::class)->latest();
    }
}
