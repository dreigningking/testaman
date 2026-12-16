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
        Schema::table('organization_subscriptions', function (Blueprint $table) {
            $table->foreignId('upgrade_from_subscription_id')
                ->nullable()
                ->after('renewal_for_subscription_id')
                ->constrained('organization_subscriptions')
                ->nullOnDelete();
            $table->index(['upgrade_from_subscription_id', 'status']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('organization_subscriptions', function (Blueprint $table) {
            $table->dropIndex(['upgrade_from_subscription_id', 'status']);
            $table->dropConstrainedForeignId('upgrade_from_subscription_id');
        });
    }
};
