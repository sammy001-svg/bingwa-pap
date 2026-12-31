<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Every minute we look for orders that a phone never finished. Without this, all orders ever made are read each time.
        // It also serves the figures of all shops together. A second index for claimed_at only made the database choose the wrong one.
        Schema::table('orders', fn (Blueprint $table) => $table->index(['status', 'delivered_at', 'agent_id']));
    }

    public function down(): void
    {
        Schema::table('orders', fn (Blueprint $table) => $table->dropIndex(['status', 'delivered_at', 'agent_id']));
    }
};
