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
        Schema::dropIfExists('test_path_pages');
    }
};
