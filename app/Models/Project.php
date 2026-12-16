<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Project extends Model
{
    use HasFactory;

    protected $fillable = [
        'organization_id',
        'project_code',
        'name',
        'description',
        'url',
        'image',
        'created_by_id',
    ];

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by_id');
    }

    public function organization()
    {
        return $this->belongsTo(Organization::class);
    }

    public function members()
    {
        return $this->hasMany(ProjectMember::class);
    }

    public function users()
    {
        return $this->belongsToMany(User::class, 'project_members')->withPivot('role', 'status', 'joined_at');
    }

    public function invitations()
    {
        return $this->hasMany(Invitation::class);
    }

    public function pages()
    {
        return $this->hasMany(Page::class)->orderBy('display_order', 'asc');
    }

    public function testPaths()
    {
        return $this->hasMany(TestPath::class);
    }

    public function testProfiles()
    {
        return $this->hasMany(TestProfile::class);
    }

    public function testSessions()
    {
        return $this->hasMany(TestSession::class);
    }

    public function testSubmissions()
    {
        return $this->hasMany(TestSubmission::class);
    }

    public function issues()
    {
        return $this->hasMany(Issue::class);
    }

    public function activities()
    {
        return $this->hasMany(ActivityLog::class)->latest();
    }
}
