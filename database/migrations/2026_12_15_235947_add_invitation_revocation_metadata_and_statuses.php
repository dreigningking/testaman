<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invitations', function (Blueprint $table): void {
            $table->enum('status', ['PENDING', 'ACCEPTED', 'EXPIRED', 'DECLINED', 'REVOKED'])
                ->default('PENDING')
                ->change();
            $table->foreignId('revoked_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('revoked_at')->nullable();
        });

        Schema::table('organization_invitations', function (Blueprint $table): void {
            $table->foreignId('revoked_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('revoked_at')->nullable();
        });
    }

    public function down(): void
    {
        DB::table('invitations')->where('status', 'REVOKED')->update(['status' => 'EXPIRED']);

        Schema::table('invitations', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('revoked_by_id');
            $table->dropColumn('revoked_at');
            $table->enum('status', ['PENDING', 'ACCEPTED', 'EXPIRED', 'DECLINED'])
                ->default('PENDING')
                ->change();
        });

        Schema::table('organization_invitations', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('revoked_by_id');
            $table->dropColumn('revoked_at');
        });
    }
};
