<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class Project extends Model
{
    use HasFactory;

    protected $fillable = [
        'organization_id',
        'project_code',
        'slug',
        'name',
        'description',
        'url',
        'image',
        'is_open_to_testers',
        'auto_approve_testers',
        'created_by_id',
    ];

    protected static function booted(): void
    {
        static::creating(function (Project $project): void {
            if (is_string($project->slug) && trim($project->slug) !== '') {
                $project->slug = Str::slug($project->slug) ?: static::generateUniqueSlug($project->name ?? 'project');

                return;
            }

            $project->slug = static::generateUniqueSlug($project->name ?? 'project');
        });
    }

    public static function generateUniqueSlug(string $name): string
    {
        $base = Str::slug($name) ?: 'project';
        $candidate = $base;
        $suffix = 2;

        while (static::query()->where('slug', $candidate)->exists()) {
            $candidate = "{$base}-{$suffix}";
            $suffix++;
        }

        return $candidate;
    }

    public function getRouteKeyName(): string
    {
        return 'slug';
    }

    protected function casts(): array
    {
        return [
            'is_open_to_testers' => 'boolean',
            'auto_approve_testers' => 'boolean',
        ];
    }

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

    public function testerApplications()
    {
        return $this->hasMany(ProjectTesterApplication::class);
    }

    public function pages()
    {
        return $this->hasMany(Page::class)->orderBy('display_order', 'asc');
    }

    public function testPaths()
    {
        return $this->hasMany(TestPath::class);
    }

    public function paths()
    {
        return $this->testPaths();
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

    public function effectiveRoleFor(User $user): ?string
    {
        $projectRole = ProjectMember::query()
            ->where('project_id', $this->id)
            ->where('user_id', $user->id)
            ->value('role');

        if ($projectRole !== null) {
            return $projectRole;
        }

        if ($this->organization_id === null) {
            return null;
        }

        $isOrgManager = OrganizationMember::query()
            ->where('organization_id', $this->organization_id)
            ->where('user_id', $user->id)
            ->whereIn('role', ['ADMIN', 'PROJECT_MANAGER'])
            ->exists();

        return $isOrgManager ? 'ADMIN' : null;
    }
}
