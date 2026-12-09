<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('philippine_national_holidays')) {
            Schema::create('philippine_national_holidays', function (Blueprint $table) {
                $table->id();
                $table->date('holiday_date')->unique();
                $table->string('name', 200);
                $table->string('classification', 40);
                $table->string('proclamation_reference', 120)->nullable();
                $table->string('source_url', 500);
                $table->char('source_hash', 64);
                $table->timestamp('verified_at');
                $table->boolean('active')->default(true);
                $table->timestamps();
                $table->index(['active', 'holiday_date']);
            });
        }

        if (!Schema::hasTable('philippine_holiday_syncs')) {
            Schema::create('philippine_holiday_syncs', function (Blueprint $table) {
                $table->unsignedSmallInteger('year')->primary();
                $table->string('status', 24)->default('unavailable');
                $table->string('source_url', 500);
                $table->char('source_hash', 64)->nullable();
                $table->unsignedSmallInteger('holiday_count')->default(0);
                $table->timestamp('last_attempt_at')->nullable();
                $table->timestamp('last_success_at')->nullable();
                $table->string('last_error', 500)->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        // These tables may contain verified holiday provenance used by ARTA
        // deadline calculations. Retain them and their records on rollback.
    }
};
