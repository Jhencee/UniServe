<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up(): void { Schema::create('personnel_assignments',function(Blueprint $t){$t->string('id',100)->primary();$t->string('staff_id',80)->nullable();$t->string('staff_name')->nullable();$t->unsignedInteger('revision')->default(0);$t->longText('history');$t->timestamps();}); }
 public function down(): void { Schema::dropIfExists('personnel_assignments'); }
};
