<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('staff_users') && !Schema::hasColumn('staff_users', 'manage_service_confidentiality')) {
            Schema::table('staff_users', fn (Blueprint $table) => $table->boolean('manage_service_confidentiality')->default(false));
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('staff_users') && Schema::hasColumn('staff_users', 'manage_service_confidentiality')) {
            Schema::table('staff_users', fn (Blueprint $table) => $table->dropColumn('manage_service_confidentiality'));
        }
    }
};
