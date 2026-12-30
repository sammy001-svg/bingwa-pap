<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agents', function (Blueprint $table) {
            $table->string('pay_type', 10)->default('paybill');
            $table->string('pay_number', 10)->nullable();
            $table->boolean('selling_on')->default(false);
        });

        // The bundles Safaricom offers, and how to reach each one in the USSD menu. Kept by our team.
        Schema::create('bundles', function (Blueprint $table) {
            $table->id();
            $table->string('name', 60);
            $table->string('validity', 60);
            $table->string('ussd_code', 20)->default('*180#');
            $table->json('menu_steps')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['name', 'validity']);
        });

        // One price can mean only one bundle in a shop, because the amount paid is what identifies the order.
        Schema::create('offers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agent_id')->constrained()->restrictOnDelete();
            $table->foreignId('bundle_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('price_cents');
            $table->timestamps();
            $table->unique(['agent_id', 'price_cents']);
            $table->unique(['agent_id', 'bundle_id']);
        });

        Schema::create('devices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agent_id')->constrained()->restrictOnDelete();
            $table->string('name', 60);
            $table->string('token_hash', 64)->nullable()->unique();
            $table->string('pair_hash', 64)->nullable()->unique();
            $table->dateTime('pair_expires_at')->nullable();
            $table->dateTime('last_seen_at')->nullable();
            $table->dateTime('revoked_at')->nullable();
            $table->timestamps();
        });

        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agent_id')->constrained()->restrictOnDelete();
            $table->foreignId('device_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('receipt', 10);
            $table->unsignedInteger('amount_cents');
            $table->string('payer_phone', 12)->nullable();
            $table->string('payer_name', 100)->nullable();
            $table->string('account', 50)->nullable();
            $table->dateTime('paid_at')->nullable();
            $table->dateTime('reversed_at')->nullable();
            $table->timestamps();
            $table->unique(['agent_id', 'receipt']);
        });

        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agent_id')->constrained()->restrictOnDelete();
            $table->foreignId('payment_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('bundle_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('device_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('recipient', 12)->nullable();
            $table->string('status', 12);
            $table->string('reason', 200)->nullable();
            $table->unsignedSmallInteger('attempt')->default(0);
            $table->unsignedTinyInteger('busy_tries')->default(0);
            $table->dateTime('next_try_at')->nullable();
            $table->dateTime('claimed_at')->nullable();
            $table->dateTime('delivered_at')->nullable();
            $table->timestamps();
            $table->index(['agent_id', 'status', 'next_try_at']);
            $table->index(['agent_id', 'created_at']);
        });
    }

    public function down(): void
    {
        foreach (['orders', 'payments', 'devices', 'offers', 'bundles'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('agents', fn (Blueprint $table) => $table->dropColumn(['pay_type', 'pay_number', 'selling_on']));
    }
};
