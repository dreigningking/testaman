<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('currencies', function (Blueprint $table): void {
            $table->id();
            $table->char('currency_code', 3)->unique();
            $table->string('currency_name');
            $table->string('currency_symbol')->nullable();
            $table->unsignedTinyInteger('minor_unit_exponent')->default(2);
            $table->string('payment_gateway')->default('paystack');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('countries', function (Blueprint $table): void {
            $table->id();
            $table->char('code', 2)->unique();
            $table->string('name');
            $table->string('slug')->unique();
            $table->string('flag', 16)->nullable();
            $table->string('phone_code', 8)->nullable();
            $table->char('currency', 3)->nullable();
            $table->string('currency_name')->nullable();
            $table->string('currency_symbol', 16)->nullable();
            $table->foreignId('currency_id')->constrained()->restrictOnDelete();
            $table->foreignId('billing_currency_id')->constrained('currencies')->restrictOnDelete();
            $table->string('language_code', 16)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('countries');
        Schema::dropIfExists('currencies');
    }
};
