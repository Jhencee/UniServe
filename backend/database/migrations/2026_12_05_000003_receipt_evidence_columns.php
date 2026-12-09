<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
 public function up(): void {
  Schema::table('personnel_assignments',function(Blueprint $table){
   $table->longText('receipt_evidence_payload')->nullable();
   $table->unsignedInteger('receipt_evidence_revision')->default(0);
  });
 }
 public function down(): void {
  if(DB::table('personnel_assignments')->where(fn($q)=>$q->whereNotNull('receipt_evidence_payload')->orWhere('receipt_evidence_revision','>',0))->exists())throw new RuntimeException('Receipt evidence exists. Preserve and verify it before rolling back.');
  Schema::table('personnel_assignments',function(Blueprint $table){$table->dropColumn(['receipt_evidence_payload','receipt_evidence_revision']);});
 }
};
