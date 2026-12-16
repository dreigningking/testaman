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
            $table->string('billing_email')->nullable();
            $table->text('provider_authorization_code')->nullable();
            $table->timestamp('auto_renew_consent_at')->nullable();
            $table->foreignId('renewal_for_subscription_id')
                ->nullable()
                ->constrained('organization_subscriptions')
                ->nullOnDelete();
            $table->timestamp('renewal_notice_sent_at')->nullable();
            $table->string('last_renewal_reference')->nullable();
            $table->index(['renewal_for_subscription_id', 'status']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('organization_subscriptions', function (Blueprint $table) {
            $table->dropIndex(['renewal_for_subscription_id', 'status']);
            $table->dropConstrainedForeignId('renewal_for_subscription_id');
            $table->dropColumn([
                'billing_email',
                'provider_authorization_code',
                'auto_renew_consent_at',
                'renewal_notice_sent_at',
                'last_renewal_reference',
            ]);
        });
    }
};
