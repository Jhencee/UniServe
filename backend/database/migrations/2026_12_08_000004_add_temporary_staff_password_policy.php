<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('staff_users')) return;

        Schema::table('staff_users', function (Blueprint $table) {
            if (!Schema::hasColumn('staff_users', 'is_temporary_password')) {
                $table->boolean('is_temporary_password')->default(false);
            }
            if (!Schema::hasColumn('staff_users', 'temporary_password_expires_at')) {
                $table->timestamp('temporary_password_expires_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('staff_users')) return;
        Schema::table('staff_users', function (Blueprint $table) {
            $columns=[];
            if (Schema::hasColumn('staff_users', 'is_temporary_password')) $columns[]='is_temporary_password';
            if (Schema::hasColumn('staff_users', 'temporary_password_expires_at')) $columns[]='temporary_password_expires_at';
            if ($columns) $table->dropColumn($columns);
        });
    }
};
