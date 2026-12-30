<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agents', function (Blueprint $table) {
            // The Paybill whose payments Safaricom sends straight to us, and since when.
            $table->string('direct_number', 10)->nullable()->after('pay_number');
            $table->timestamp('direct_at')->nullable()->after('direct_number');
        });
        // "unsure": it came to the secret address, but not from a known Safaricom address.
        Schema::table('payments', fn (Blueprint $table) => $table->string('source', 6)->default('sms')->after('receipt'));
    }

    public function down(): void
    {
        Schema::table('payments', fn (Blueprint $table) => $table->dropColumn('source'));
        Schema::table('agents', fn (Blueprint $table) => $table->dropColumn(['direct_number', 'direct_at']));
    }
};
