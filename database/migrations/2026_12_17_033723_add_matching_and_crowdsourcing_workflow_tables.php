<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('projects', function (Blueprint $table): void {
            $table->boolean('is_open_to_testers')->default(false)->after('image');
            $table->boolean('auto_approve_testers')->default(false)->after('is_open_to_testers');
        });

        Schema::create('tester_profiles', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('name')->nullable();
            $table->string('device_type');
            $table->string('operating_system');
            $table->string('browser')->nullable();
            $table->unsignedInteger('screen_width')->nullable();
            $table->unsignedInteger('screen_height')->nullable();
            $table->string('language')->default('English');
            $table->string('currency')->default('USD');
            $table->json('custom_parameters')->nullable();
            $table->text('additional_information')->nullable();
            $table->timestamps();

            $table->index('user_id');
        });

        Schema::table('test_profiles', function (Blueprint $table): void {
            $table->string('name')->nullable()->after('project_id');
            $table->unsignedInteger('min_screen_width')->nullable()->after('browser');
            $table->unsignedInteger('max_screen_width')->nullable()->after('min_screen_width');
            $table->unsignedInteger('min_screen_height')->nullable()->after('max_screen_width');
            $table->unsignedInteger('max_screen_height')->nullable()->after('min_screen_height');
            $table->json('custom_parameters')->nullable()->after('currency');
            $table->text('test_credentials')->nullable()->after('custom_parameters');
        });

        // Migrate any legacy personal profiles (project_id IS NULL) into tester_profiles.
        $legacyPersonalProfiles = DB::table('test_profiles')
            ->whereNull('project_id')
            ->get();

        foreach ($legacyPersonalProfiles as $legacy) {
            DB::table('tester_profiles')->insert([
                'user_id' => $legacy->user_id,
                'name' => null,
                'device_type' => $legacy->device_type,
                'operating_system' => $legacy->operating_system,
                'browser' => $legacy->browser,
                'screen_width' => null,
                'screen_height' => null,
                'language' => $legacy->language ?? 'English',
                'currency' => $legacy->currency ?? 'USD',
                'custom_parameters' => null,
                'additional_information' => $legacy->additional_information,
                'created_at' => $legacy->created_at ?? now(),
                'updated_at' => $legacy->updated_at ?? now(),
            ]);

            $isReferenced = DB::table('test_sessions')->where('test_profile_id', $legacy->id)->exists()
                || DB::table('issues')->where('test_profile_id', $legacy->id)->exists()
                || DB::table('test_submissions')->where('test_profile_id', $legacy->id)->exists();

            if (! $isReferenced) {
                DB::table('test_profiles')->where('id', $legacy->id)->delete();
            }
        }

        Schema::create('project_tester_applications', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('test_profile_id')->constrained('test_profiles')->cascadeOnDelete();
            $table->foreignId('tester_profile_id')->constrained('tester_profiles')->cascadeOnDelete();
            $table->text('message')->nullable();
            $table->string('status')->default('PENDING');
            $table->foreignId('reviewed_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();

            $table->index(['project_id', 'status']);
            $table->index(['user_id', 'status']);
        });

        Schema::table('test_sessions', function (Blueprint $table): void {
            $table->foreignId('tester_profile_id')->nullable()->after('test_profile_id')->constrained('tester_profiles')->nullOnDelete();
            $table->unsignedInteger('detected_screen_width')->nullable()->after('tester_profile_id');
            $table->unsignedInteger('detected_screen_height')->nullable()->after('detected_screen_width');
        });

        Schema::table('test_submissions', function (Blueprint $table): void {
            $table->string('tag')->default('ISSUE')->after('feedback');
            $table->string('review_status')->default('PENDING_REVIEW')->after('tag');
            $table->foreignId('reviewed_by_id')->nullable()->after('review_status')->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable()->after('reviewed_by_id');
            $table->unsignedInteger('detected_screen_width')->nullable()->after('reviewed_at');
            $table->unsignedInteger('detected_screen_height')->nullable()->after('detected_screen_width');

            $table->index(['project_id', 'tag']);
            $table->index(['project_id', 'review_status']);
        });

        Schema::create('test_submission_comments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('test_submission_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->text('body');
            $table->timestamps();

            $table->index(['test_submission_id', 'created_at']);
        });

        Schema::table('issues', function (Blueprint $table): void {
            $table->foreignId('test_submission_id')->nullable()->after('test_session_id')->constrained('test_submissions')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('issues', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('test_submission_id');
        });

        Schema::dropIfExists('test_submission_comments');

        Schema::table('test_submissions', function (Blueprint $table): void {
            $table->dropIndex(['project_id', 'tag']);
            $table->dropIndex(['project_id', 'review_status']);
            $table->dropConstrainedForeignId('reviewed_by_id');
            $table->dropColumn([
                'tag',
                'review_status',
                'reviewed_at',
                'detected_screen_width',
                'detected_screen_height',
            ]);
        });

        Schema::table('test_sessions', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('tester_profile_id');
            $table->dropColumn(['detected_screen_width', 'detected_screen_height']);
        });

        Schema::dropIfExists('project_tester_applications');

        Schema::table('test_profiles', function (Blueprint $table): void {
            $table->dropColumn([
                'name',
                'min_screen_width',
                'max_screen_width',
                'min_screen_height',
                'max_screen_height',
                'custom_parameters',
                'test_credentials',
            ]);
        });

        Schema::dropIfExists('tester_profiles');

        Schema::table('projects', function (Blueprint $table): void {
            $table->dropColumn(['is_open_to_testers', 'auto_approve_testers']);
        });
    }
};
