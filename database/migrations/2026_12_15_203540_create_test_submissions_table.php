<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('test_submissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->foreignId('test_session_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('test_profile_id')->constrained()->cascadeOnDelete();
            $table->foreignId('test_path_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('page_id')->constrained()->cascadeOnDelete();
            $table->foreignId('section_id')->nullable()->constrained()->nullOnDelete();
            $table->text('feedback');
            $table->timestamp('submitted_at');
            $table->timestamps();

            $table->index(['project_id', 'submitted_at']);
            $table->index(['user_id', 'submitted_at']);
        });

        Schema::create('test_submission_attachments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('test_submission_id')->constrained()->cascadeOnDelete();
            $table->string('file_path');
            $table->string('original_name');
            $table->string('mime_type');
            $table->unsignedBigInteger('file_size');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('test_submission_attachments');
        Schema::dropIfExists('test_submissions');
    }
};
