<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

#[Fillable(['name', 'email', 'password', 'profile_image', 'free_organization_claimed_at'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable implements MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'free_organization_claimed_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    public function memberships()
    {
        return $this->hasMany(ProjectMember::class);
    }

    public function organizationMemberships()
    {
        return $this->hasMany(OrganizationMember::class);
    }

    public function organizations()
    {
        return $this->belongsToMany(Organization::class, 'organization_members')
            ->withPivot('role', 'joined_at')
            ->withTimestamps();
    }

    public function projects()
    {
        return $this->belongsToMany(Project::class, 'project_members')->withPivot('role', 'status', 'joined_at');
    }

    public function testProfiles()
    {
        return $this->hasMany(TestProfile::class);
    }

    public function testerProfiles()
    {
        return $this->hasMany(TesterProfile::class);
    }

    public function testSessions()
    {
        return $this->hasMany(TestSession::class);
    }

    public function reportedIssues()
    {
        return $this->hasMany(Issue::class, 'reported_by_id');
    }

    public function assignedIssues()
    {
        return $this->hasMany(Issue::class, 'assigned_to_id');
    }

    public function notifications()
    {
        return $this->hasMany(Notification::class);
    }
}
