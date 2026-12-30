<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Tokens we made to sell. Until the first batch exists, sales have no limit.
        Schema::create('token_batches', function (Blueprint $table) {
            $table->id();
            $table->integer('tokens');
            // Filled for the automatic morning batch only, so that a day can never get two.
            $table->date('auto_day')->nullable()->unique();
            // The newest token entry at that moment. Older entries were never part of this stock.
            $table->unsignedBigInteger('after_entry')->default(0);
            $table->foreignId('user_id')->nullable()->constrained()->restrictOnDelete();
            $table->timestamp('created_at')->nullable()->index();
        });
        Schema::table('token_purchases', fn (Blueprint $table) => $table->index(['status', 'reviewed_at']));
        Schema::table('token_entries', fn (Blueprint $table) => $table->index(['kind', 'created_at']));
    }

    public function down(): void
    {
        Schema::table('token_entries', fn (Blueprint $table) => $table->dropIndex(['kind', 'created_at']));
        Schema::table('token_purchases', fn (Blueprint $table) => $table->dropIndex(['status', 'reviewed_at']));
        Schema::dropIfExists('token_batches');
    }
};
