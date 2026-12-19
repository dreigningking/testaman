<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('test_submissions', function (Blueprint $table): void {
            $table->string('processing_status')->default('READY')->after('review_status');
            $table->text('processing_error')->nullable()->after('processing_status');

            $table->index(['project_id', 'processing_status'], 'test_submissions_project_processing_status_index');
        });

        Schema::create('staged_submission_uploads', function (Blueprint $table): void {
            $table->id();
            $table->string('upload_uuid', 64)->unique();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->foreignId('test_submission_id')->nullable()->constrained('test_submissions')->nullOnDelete();
            $table->string('original_name');
            $table->string('client_mime_type')->nullable();
            $table->unsignedInteger('total_chunks');
            $table->unsignedInteger('received_chunks')->default(0);
            $table->unsignedBigInteger('total_size')->default(0);
            $table->string('status')->default('UPLOADING');
            $table->string('temp_directory');
            $table->timestamps();

            $table->index(['user_id', 'project_id', 'status'], 'staged_uploads_user_project_status_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staged_submission_uploads');

        Schema::table('test_submissions', function (Blueprint $table): void {
            $table->dropIndex('test_submissions_project_processing_status_index');
            $table->dropColumn(['processing_status', 'processing_error']);
        });
    }
};
