<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class TestPath extends Model
{
    use HasFactory;

    protected $fillable = [
        'project_id',
        'name',
        'slug',
    ];

    protected static function booted(): void
    {
        static::creating(function (TestPath $path): void {
            if (is_string($path->slug) && trim($path->slug) !== '') {
                $path->slug = Str::slug($path->slug) ?: static::generateUniqueSlug((int) $path->project_id, $path->name ?? 'path');

                return;
            }

            $path->slug = static::generateUniqueSlug((int) $path->project_id, $path->name ?? 'path');
        });
    }

    public static function generateUniqueSlug(int $projectId, string $name): string
    {
        $base = Str::slug($name) ?: 'path';
        $candidate = $base;
        $suffix = 2;

        while (static::query()->where('project_id', $projectId)->where('slug', $candidate)->exists()) {
            $candidate = "{$base}-{$suffix}";
            $suffix++;
        }

        return $candidate;
    }

    public function getRouteKeyName(): string
    {
        return 'slug';
    }

    public function project()
    {
        return $this->belongsTo(Project::class);
    }

    public function pages()
    {
        return $this->belongsToMany(Page::class, 'test_path_pages')
            ->withPivot('display_order')
            ->withTimestamps()
            ->orderByPivot('display_order');
    }

    public function submissions()
    {
        return $this->hasMany(TestSubmission::class, 'test_path_id');
    }
}
