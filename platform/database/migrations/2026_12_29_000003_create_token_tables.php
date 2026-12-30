<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agents', fn (Blueprint $table) => $table->integer('tokens')->default(0));

        Schema::create('settings', function (Blueprint $table) {
            $table->string('name', 40)->primary();
            $table->string('value', 200)->nullable();
        });

        Schema::create('token_packages', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('tokens');
            $table->unsignedInteger('price_cents');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('token_purchases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agent_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('tokens');
            $table->unsignedInteger('price_cents');
            $table->string('receipt', 10)->index();
            // Filled only on approval, so a false claim cannot block the person who really paid.
            $table->string('approved_receipt', 10)->nullable()->unique();
            $table->string('status', 10)->default('pending')->index();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
        });

        // Every change to a balance. The unique keys make charging or crediting twice impossible.
        Schema::create('token_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agent_id')->constrained()->restrictOnDelete();
            $table->integer('change');
            $table->integer('balance');
            $table->string('kind', 10);
            $table->foreignId('order_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->foreignId('token_purchase_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('note', 200)->nullable();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        foreach (['token_entries', 'token_purchases', 'token_packages', 'settings'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('agents', fn (Blueprint $table) => $table->dropColumn('tokens'));
    }
};
