<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up(): void {
  Schema::create('transaction_lifecycles',function(Blueprint $t){
   $t->string('assignment_key',100)->primary();$t->string('reference',100);$t->string('status',40)->nullable();$t->unsignedInteger('revision')->default(0);$t->longText('history');$t->timestamps();
  });
 }
 public function down(): void { Schema::dropIfExists('transaction_lifecycles'); }
};
