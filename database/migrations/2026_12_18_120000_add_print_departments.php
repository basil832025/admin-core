<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bs_departments', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->string('api_base_url');
            $table->text('api_key');
            $table->string('tenant_code', 64)->nullable();
            $table->string('printer_selector')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('department_id')->nullable()->constrained('bs_departments')->restrictOnDelete();
        });

        Schema::table('bs_print_operation_profiles', function (Blueprint $table) {
            $table->foreignId('department_id')->nullable()->constrained('bs_departments')->restrictOnDelete();
            $table->unique(['department_id', 'operation_code'], 'print_department_operation_unique');
            $table->dropUnique(['operation_code']);
        });
    }

    public function down(): void
    {
        if (DB::table('bs_departments')->exists()) {
            throw new RuntimeException('Export department settings and remove departments before rollback.');
        }

        Schema::table('bs_print_operation_profiles', function (Blueprint $table) {
            $table->unique('operation_code');
            $table->dropForeign(['department_id']);
            $table->dropUnique('print_department_operation_unique');
            $table->dropColumn('department_id');
        });
        Schema::table('users', fn (Blueprint $table) => $table->dropConstrainedForeignId('department_id'));
        Schema::drop('bs_departments');
    }
};
