<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('projects', function (Blueprint $table): void {
            $table->index(['is_open_to_testers', 'organization_id'], 'projects_marketplace_lookup_index');
        });

        Schema::table('test_sessions', function (Blueprint $table): void {
            $table->index('tester_profile_id', 'test_sessions_tester_profile_id_index');
        });

        Schema::table('issues', function (Blueprint $table): void {
            $table->index('test_submission_id', 'issues_test_submission_id_index');
        });
    }

    public function down(): void
    {
        Schema::table('issues', function (Blueprint $table): void {
            $table->dropIndex('issues_test_submission_id_index');
        });

        Schema::table('test_sessions', function (Blueprint $table): void {
            $table->dropIndex('test_sessions_tester_profile_id_index');
        });

        Schema::table('projects', function (Blueprint $table): void {
            $table->dropIndex('projects_marketplace_lookup_index');
        });
    }
};
