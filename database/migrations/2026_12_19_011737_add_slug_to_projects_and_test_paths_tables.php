<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('projects', function (Blueprint $table): void {
            $table->string('slug')->nullable()->after('project_code');
        });

        $usedProjectSlugs = [];
        foreach (DB::table('projects')->orderBy('id')->get(['id', 'name']) as $project) {
            $base = Str::slug((string) $project->name) ?: 'project';
            $candidate = $base;
            $suffix = 2;
            while (isset($usedProjectSlugs[$candidate])) {
                $candidate = "{$base}-{$suffix}";
                $suffix++;
            }
            $usedProjectSlugs[$candidate] = true;
            DB::table('projects')->where('id', $project->id)->update(['slug' => $candidate]);
        }

        Schema::table('projects', function (Blueprint $table): void {
            $table->unique('slug', 'projects_slug_unique');
        });

        Schema::table('test_paths', function (Blueprint $table): void {
            $table->string('slug')->nullable()->after('name');
        });

        $usedPathSlugs = [];
        foreach (DB::table('test_paths')->orderBy('id')->get(['id', 'project_id', 'name']) as $path) {
            $projectId = (int) $path->project_id;
            $base = Str::slug((string) $path->name) ?: 'path';
            $candidate = $base;
            $suffix = 2;
            while (isset($usedPathSlugs[$projectId][$candidate])) {
                $candidate = "{$base}-{$suffix}";
                $suffix++;
            }
            $usedPathSlugs[$projectId][$candidate] = true;
            DB::table('test_paths')->where('id', $path->id)->update(['slug' => $candidate]);
        }

        Schema::table('test_paths', function (Blueprint $table): void {
            $table->unique(['project_id', 'slug'], 'test_paths_project_slug_unique');
        });
    }

    public function down(): void
    {
        Schema::table('test_paths', function (Blueprint $table): void {
            $table->dropUnique('test_paths_project_slug_unique');
            $table->dropColumn('slug');
        });

        Schema::table('projects', function (Blueprint $table): void {
            $table->dropUnique('projects_slug_unique');
            $table->dropColumn('slug');
        });
    }
};
