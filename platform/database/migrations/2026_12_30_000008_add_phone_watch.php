<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('devices', function (Blueprint $table) {
            // When it last asked for an order, so it could have sent one. Being seen is not enough: a locked phone still answers.
            $table->dateTime('ready_at')->nullable()->after('last_seen_at');
            $table->dateTime('stopped_at')->nullable()->after('ready_at');
            $table->string('trouble', 10)->nullable()->after('stopped_at');
        });
        Schema::table('agents', fn (Blueprint $table) => $table->dateTime('quiet_told_at')->nullable()->after('selling_on'));
    }

    public function down(): void
    {
        Schema::table('agents', fn (Blueprint $table) => $table->dropColumn('quiet_told_at'));
        Schema::table('devices', fn (Blueprint $table) => $table->dropColumn(['ready_at', 'stopped_at', 'trouble']));
    }
};
