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
        Schema::create('pages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->string('title');
            $table->text('description')->nullable();
            $table->string('url')->nullable();
            $table->string('image')->nullable();
            $table->text('instructions')->nullable();
            $table->integer('display_order')->default(0);
            $table->text('features')->nullable();
            $table->string('capture_preference')->default('video');
            $table->timestamps();
        });
        Schema::create('sections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('page_id')->constrained('pages')->cascadeOnDelete();
            $table->string('title');
            $table->text('description')->nullable();
            $table->integer('display_order')->default(0);
            $table->text('features')->nullable();
            $table->timestamps();
        });
        Schema::create('test_paths', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->string('name');
            $table->timestamps();

            $table->unique(['project_id', 'name']);
        });
        Schema::create('test_path_pages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('test_path_id')->constrained('test_paths')->cascadeOnDelete();
            $table->foreignId('page_id')->constrained('pages')->cascadeOnDelete();
            $table->unsignedInteger('display_order')->default(1);
            $table->timestamps();

            $table->unique(['test_path_id', 'page_id']);
            $table->unique(['test_path_id', 'display_order']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('test_paths_pages');
        Schema::dropIfExists('test_paths');
        Schema::dropIfExists('sections');
        Schema::dropIfExists('pages');

    }
};
