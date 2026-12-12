<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('system_audit')) return;
        Schema::table('system_audit', function (Blueprint $table) {
            if (!Schema::hasColumn('system_audit', 'actor_email')) $table->string('actor_email', 120)->nullable();
            if (!Schema::hasColumn('system_audit', 'actor_role')) $table->string('actor_role', 20)->nullable();
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('system_audit')) return;
        $columns=[];
        foreach (['actor_email','actor_role'] as $column) if (Schema::hasColumn('system_audit', $column)) $columns[]=$column;
        if ($columns) Schema::table('system_audit', fn (Blueprint $table) => $table->dropColumn($columns));
    }
};
