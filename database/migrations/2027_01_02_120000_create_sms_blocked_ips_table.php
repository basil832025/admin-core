<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('bs_sms_blocked_ips', function (Blueprint $table) {
            $table->id();
            $table->string('ip', 45)->unique();
            $table->char('country', 2)->index();
            $table->text('network');
            $table->string('reason', 32);
            $table->string('last_phone', 32);
            $table->unsignedBigInteger('blocks')->default(1);
            $table->dateTime('last_blocked_at')->index();
            $table->dateTime('released_at')->nullable();
            $table->json('daily_repeats')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bs_sms_blocked_ips');
    }
};
