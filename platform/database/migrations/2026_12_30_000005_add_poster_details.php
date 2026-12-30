<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bundles', function (Blueprint $table) {
            // Data and Tunukiwa both have a "750MB, 24 hours".
            $table->unique(['kind', 'name', 'validity']);
            $table->dropUnique(['name', 'validity']);
            // Null means we do not say anything about it on the poster.
            $table->boolean('once_daily')->nullable()->after('validity');
        });
        Schema::table('agents', function (Blueprint $table) {
            $table->string('contact_phone', 12)->nullable()->after('pay_number');
            $table->string('slogan', 40)->nullable()->after('contact_phone');
        });
    }

    public function down(): void
    {
        Schema::table('agents', function (Blueprint $table) {
            $table->dropColumn(['contact_phone', 'slogan']);
        });
        Schema::table('bundles', function (Blueprint $table) {
            $table->unique(['name', 'validity']);
            $table->dropUnique(['kind', 'name', 'validity']);
            $table->dropColumn('once_daily');
        });
    }
};
