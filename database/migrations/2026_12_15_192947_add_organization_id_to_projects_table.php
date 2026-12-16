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
        if (! Schema::hasColumn('projects', 'organization_id')) {
            Schema::table('projects', function (Blueprint $table) {
                $table->foreignId('organization_id')->nullable();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasColumn('projects', 'organization_id')) {
            Schema::table('projects', function (Blueprint $table) {
                $table->dropColumn('organization_id');
            });
        }
    }
};
