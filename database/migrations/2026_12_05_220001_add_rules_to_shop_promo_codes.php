<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bs_shop_promo_codes', function (Blueprint $table) {
            $table->json('rules')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('bs_shop_promo_codes', function (Blueprint $table) {
            $table->dropColumn('rules');
        });
    }
};
