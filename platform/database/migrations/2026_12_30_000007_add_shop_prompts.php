<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A shop's own Daraja keys. The keys are encrypted with APP_KEY, so a copy of the database alone cannot open them.
        Schema::create('mpesa_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agent_id')->unique()->constrained()->restrictOnDelete();
            // The number these keys belong to. They stop counting when the shop changes its number.
            $table->string('pay_type', 10);
            $table->string('pay_number', 10);
            $table->string('shortcode', 10);
            $table->text('consumer_key');
            $table->text('consumer_secret');
            $table->text('passkey')->nullable();
            $table->timestamps();
        });

        // A customer buying on a shop's page. The order itself is only made after M-Pesa says it was paid.
        Schema::create('checkouts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agent_id')->constrained()->restrictOnDelete();
            $table->foreignId('bundle_id')->constrained()->restrictOnDelete();
            $table->foreignId('order_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('token', 40)->unique();
            $table->unsignedInteger('amount_cents');
            $table->string('payer', 12);
            $table->string('recipient', 12);
            $table->string('status', 10)->default('pending');
            $table->string('reason', 200)->nullable();
            $table->string('receipt', 10)->nullable();
            $table->string('checkout_id', 100)->nullable()->unique();
            $table->dateTime('checked_at')->nullable();
            $table->dateTime('paid_at')->nullable();
            $table->timestamps();
            $table->unique(['agent_id', 'receipt']);
            $table->index(['status', 'created_at']);
            $table->index(['agent_id', 'payer', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('checkouts');
        Schema::dropIfExists('mpesa_accounts');
    }
};
