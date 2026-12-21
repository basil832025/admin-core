<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bs_shop_prros', function (Blueprint $t) {
            $t->string('provider', 20)->default('cashalot');
            $t->boolean('is_test')->default(false);
            $t->text('checkbox_license')->nullable();
            $t->text('checkbox_pin')->nullable();
            $t->longText('protected_key')->nullable();
            $t->text('protected_password')->nullable();
            $t->unsignedSmallInteger('checkbox_tax')->nullable();
            $t->boolean('checkbox_sms')->default(false);
        });
        foreach (['bs_cashalot_logs', 'bs_cashalot_command_logs'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->string('provider', 20)->default('cashalot')->index();
                $t->unsignedBigInteger('prro_id')->nullable()->index();
                $t->unsignedInteger('duration_ms')->nullable();
            });
        }
        Schema::table('bs_cashalot_logs', function (Blueprint $t) {
            $t->string('operation', 16)->nullable();
            $t->string('register_number')->nullable();
            $t->uuid('external_id')->nullable()->unique();
            $t->unsignedBigInteger('source_id')->nullable();
            $t->string('email_status', 24)->nullable();
            $t->boolean('test_mode')->nullable();
            $t->unsignedBigInteger('operator_id')->nullable();
        });
        Schema::create('bs_shop_fiscal_attempts', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('receipt_id')->index();
            $t->string('action', 48);
            $t->string('status', 32);
            $t->unsignedBigInteger('user_id')->nullable();
            $t->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        if (DB::table('bs_shop_prros')->where('provider', '!=', 'cashalot')
            ->orWhereNotNull('protected_key')->orWhereNotNull('protected_password')->orWhere('is_test', true)->exists()
            || DB::table('bs_cashalot_logs')->whereNotNull('operation')->exists()
            || DB::table('bs_cashalot_command_logs')->where('provider', '!=', 'cashalot')->exists()) {
            throw new LogicException('Rollback would discard credentials or fiscal history.');
        }
        Schema::dropIfExists('bs_shop_fiscal_attempts');
        Schema::table('bs_cashalot_logs', function (Blueprint $t) {
            $t->dropUnique(['external_id']);
            $t->dropColumn(['operation', 'register_number', 'external_id', 'source_id', 'email_status', 'test_mode', 'operator_id']);
        });
        foreach (['bs_cashalot_logs', 'bs_cashalot_command_logs'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->dropIndex(['provider']);
                $t->dropIndex(['prro_id']);
                $t->dropColumn(['provider', 'prro_id', 'duration_ms']);
            });
        }
        Schema::table('bs_shop_prros', function (Blueprint $t) {
            $t->dropColumn(['provider', 'is_test', 'checkbox_license', 'checkbox_pin', 'protected_key',
                'protected_password', 'checkbox_tax', 'checkbox_sms']);
        });
    }
};
