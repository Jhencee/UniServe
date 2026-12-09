<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
 public function up(): void {
  if (Schema::hasTable('staff_users')) Schema::table('staff_users', function(Blueprint $table){
   if (!Schema::hasColumn('staff_users','arta_immediate_supervisor')) $table->boolean('arta_immediate_supervisor')->default(false);
   if (!Schema::hasColumn('staff_users','arta_agency_head')) $table->boolean('arta_agency_head')->default(false);
   if (!Schema::hasColumn('staff_users','arta_authority_designation')) $table->string('arta_authority_designation',160)->nullable();
   if (!Schema::hasColumn('staff_users','arta_authority_reference')) $table->string('arta_authority_reference',500)->nullable();
   if (!Schema::hasColumn('staff_users','arta_authority_recorded_by')) $table->string('arta_authority_recorded_by',80)->nullable();
   if (!Schema::hasColumn('staff_users','arta_authority_recorded_at')) $table->timestamp('arta_authority_recorded_at')->nullable();
  });
 }
 public function down(): void {
  if (Schema::hasTable('staff_users')) Schema::table('staff_users', function(Blueprint $table){
   foreach(['arta_immediate_supervisor','arta_agency_head','arta_authority_designation','arta_authority_reference','arta_authority_recorded_by','arta_authority_recorded_at'] as $column) if(Schema::hasColumn('staff_users',$column)) $table->dropColumn($column);
  });
 }
};
