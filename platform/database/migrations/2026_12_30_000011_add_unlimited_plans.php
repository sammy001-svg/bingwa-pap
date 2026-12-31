<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The price list holds tokens, or a number of days on which orders use no tokens.
        Schema::table('token_packages', function (Blueprint $table) {
            $table->string('name', 40)->nullable()->after('id');
            $table->unsignedSmallInteger('days')->nullable()->after('tokens');
        });
        Schema::table('token_purchases', function (Blueprint $table) {
            $table->unsignedSmallInteger('days')->nullable()->after('tokens');
            // When the days that were bought are over, for the receipt.
            $table->dateTime('ends_at')->nullable()->after('days');
        });
        Schema::table('agents', function (Blueprint $table) {
            $table->dateTime('unlimited_until')->nullable()->index()->after('tokens');
            // 1: told that the plan ends soon. 2: told that it has ended.
            $table->unsignedTinyInteger('plan_told')->default(0)->after('unlimited_until');
        });

        // Our SMS company is not named on any page, so not in the old reasons either.
        foreach (['The Onfon account' => 'The SMS account', 'Onfon Media' => 'The SMS service', 'Onfon' => 'The SMS service'] as $old => $new) {
            DB::table('sms_logs')->where('reason', 'like', "%$old%")->update(['reason' => DB::raw("left(replace(reason, '$old', '$new'), 200)")]);
        }
    }

    public function down(): void
    {
        Schema::table('agents', function (Blueprint $table) {
            $table->dropIndex(['unlimited_until']);
            $table->dropColumn(['unlimited_until', 'plan_told']);
        });
        Schema::table('token_purchases', fn (Blueprint $table) => $table->dropColumn(['days', 'ends_at']));
        Schema::table('token_packages', fn (Blueprint $table) => $table->dropColumn(['name', 'days']));
    }
};
