<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A shop that sends its customers' receipts from its own Onfon account.
        Schema::create('sms_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agent_id')->unique()->constrained()->restrictOnDelete();
            $table->string('client_id', 200);
            $table->text('api_key');
            $table->text('access_key')->nullable();
            $table->string('sender', 11);
            $table->timestamps();
        });

        Schema::table('sms_logs', function (Blueprint $table) {
            // Onfon numbers its messages with letters too.
            $table->string('provider_id', 100)->nullable()->change();
            // Empty for texts from our own account.
            $table->foreignId('agent_id')->nullable()->constrained()->restrictOnDelete();
        });

        DB::table('settings')->where(['name' => 'receipts_by', 'value' => 'shanfix'])->update(['value' => 'platform']);
    }

    public function down(): void
    {
        DB::table('settings')->where(['name' => 'receipts_by', 'value' => 'platform'])->update(['value' => 'shanfix']);
        DB::table('sms_logs')->whereNotNull('provider_id')->where('provider_id', 'not regexp', '^[0-9]{1,18}$')->update(['provider_id' => null]);
        Schema::table('sms_logs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('agent_id');
            $table->unsignedBigInteger('provider_id')->nullable()->change();
        });
        Schema::dropIfExists('sms_accounts');
    }
};
