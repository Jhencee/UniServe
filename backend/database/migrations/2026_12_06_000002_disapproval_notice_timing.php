<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
 public function up(): void { if(Schema::hasTable('notification_outbox')) Schema::table('notification_outbox',function(Blueprint $table){ if(!Schema::hasColumn('notification_outbox','compliance_deadline'))$table->timestamp('compliance_deadline')->nullable(); if(!Schema::hasColumn('notification_outbox','compliance_timing_status'))$table->string('compliance_timing_status',24)->nullable(); }); }
 public function down(): void { if(Schema::hasTable('notification_outbox')) Schema::table('notification_outbox',function(Blueprint $table){ foreach(['compliance_deadline','compliance_timing_status'] as $c)if(Schema::hasColumn('notification_outbox',$c))$table->dropColumn($c); }); }
};
