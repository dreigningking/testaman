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
        'submitted_at',
    ];

    protected $hidden = [
        'attachments.file_path',
    ];

    protected function casts(): array
    {
        return [
            'submitted_at' => 'datetime',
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
}
