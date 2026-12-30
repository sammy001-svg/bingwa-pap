<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What was sent and how it went. Never the words, because they can hold sign-in codes.
        Schema::create('sms_logs', function (Blueprint $table) {
            $table->id();
            $table->string('phone', 12)->index();
            $table->string('kind', 10);
            $table->string('status', 10);
            $table->unsignedBigInteger('provider_id')->nullable();
            $table->string('reason', 200)->nullable();
            $table->timestamp('created_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sms_logs');
    }
};
