<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bundles', function (Blueprint $table) {
            // Null for the bundles that we offer to every shop.
            $table->foreignId('agent_id')->nullable()->after('id')->constrained()->restrictOnDelete();
            // Two shops may add the same bundle, each with the steps that work on its own phone.
            $table->unique(['agent_id', 'kind', 'name', 'validity']);
            $table->dropUnique(['kind', 'name', 'validity']);
        });
    }

    public function down(): void
    {
        Schema::table('bundles', function (Blueprint $table) {
            $table->dropForeign(['agent_id']);
            $table->dropUnique(['agent_id', 'kind', 'name', 'validity']);
            $table->dropColumn('agent_id');
            $table->unique(['kind', 'name', 'validity']);
        });
    }
};
