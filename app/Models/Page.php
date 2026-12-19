<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Page extends Model
{
    use HasFactory;

    protected $fillable = [
        'project_id',
        'title',
        'description',
        'url',
        'image',
        'instructions',
        'features',
        'suggested_sections',
        'capture_preference',
        'display_order',
    ];

    protected function casts(): array
    {
        return [
            'suggested_sections' => 'array',
        ];
    }

    public function project()
    {
        return $this->belongsTo(Project::class);
    }

    public function sections()
    {
        return $this->hasMany(Section::class)->orderBy('display_order', 'asc');
    }

    public function issues()
    {
        return $this->hasMany(Issue::class);
    }

    public function testPaths()
    {
        return $this->belongsToMany(TestPath::class, 'test_path_pages')
            ->withPivot('display_order')
            ->withTimestamps();
    }
}
