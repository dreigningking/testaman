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
            $table->enum('status', ['PENDING', 'ACCEPTED', 'EXPIRED', 'DECLINED', 'REVOKED', 'INVALID'])
                ->default('PENDING')
                ->change();
        });
    }

    public function down(): void
    {
        DB::table('invitations')->where('status', 'INVALID')->update(['status' => 'EXPIRED']);

        Schema::table('invitations', function (Blueprint $table): void {
            $table->enum('status', ['PENDING', 'ACCEPTED', 'EXPIRED', 'DECLINED', 'REVOKED'])
                ->default('PENDING')
                ->change();
        });
    }
};
