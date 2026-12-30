<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('token_purchases', function (Blueprint $table) {
            // A payment by prompt has no M-Pesa code until M-Pesa tells us.
            $table->string('receipt', 10)->nullable()->change();
            $table->string('method', 6)->default('code')->after('status');
            $table->string('phone', 12)->nullable()->after('method');
            $table->string('checkout_id', 100)->nullable()->unique()->after('phone');
            $table->string('reason', 200)->nullable()->after('checkout_id');
            $table->timestamp('checked_at')->nullable()->after('reason');
        });
    }

    public function down(): void
    {
        Schema::table('token_purchases', fn (Blueprint $table) => $table->dropColumn(['method', 'phone', 'checkout_id', 'reason', 'checked_at']));
    }
};
