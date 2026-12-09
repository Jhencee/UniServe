<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB,Schema};

beforeEach(function(){
 Schema::create('staff_users',function(Blueprint $t){$t->string('id')->primary();$t->string('role');$t->boolean('is_active');});DB::table('staff_users')->insert(['id'=>'head','role'=>'SUPER_ADMIN','is_active'=>true]);
 Schema::create('personnel_assignments',function(Blueprint $t){$t->string('id')->primary();$t->string('staff_id')->nullable();$t->unsignedInteger('revision')->default(0);$t->longText('history');});
 DB::table('personnel_assignments')->insert(['id'=>'queue:original','staff_id'=>'staff','revision'=>3,'history'=>'[{"previous":"history"}]']);
});
afterEach(function(){Schema::dropIfExists('personnel_assignments');Schema::dropIfExists('staff_users');});

it('preserves assignments on migration and permits empty rollback',function(){
 $migration=require database_path('migrations/2026_12_05_000003_receipt_evidence_columns.php');$migration->up();$row=DB::table('personnel_assignments')->first();
 expect($row->staff_id)->toBe('staff')->and((int)$row->revision)->toBe(3)->and($row->history)->toBe('[{"previous":"history"}]')->and($row->receipt_evidence_payload)->toBeNull()->and((int)$row->receipt_evidence_revision)->toBe(0);
 $migration->down();expect(Schema::hasColumn('personnel_assignments','receipt_evidence_payload'))->toBeFalse()->and(DB::table('personnel_assignments')->value('staff_id'))->toBe('staff');
});
it('refuses to roll back populated receipt evidence',function(){
 $migration=require database_path('migrations/2026_12_05_000003_receipt_evidence_columns.php');$migration->up();DB::table('personnel_assignments')->update(['receipt_evidence_payload'=>'encrypted-evidence']);
 try{$migration->down();$this->fail('Rollback must reject populated evidence.');}catch(RuntimeException $e){expect($e->getMessage())->toContain('Receipt evidence exists');}
 expect(DB::table('personnel_assignments')->value('receipt_evidence_payload'))->toBe('encrypted-evidence');
});
it('restores compatible older backup schemas only when no receipt evidence would be lost',function(){
 $backup=\App\Support\DatabaseBackup::snapshot();$migration=require database_path('migrations/2026_12_05_000003_receipt_evidence_columns.php');$migration->up();
 $decoded=\App\Support\DatabaseBackup::decode($backup);expect($decoded['personnel_assignments'][0]['receipt_evidence_payload'])->toBeNull()->and($decoded['personnel_assignments'][0]['receipt_evidence_revision'])->toBe(0);
 DB::table('personnel_assignments')->where('id','queue:original')->update(['receipt_evidence_payload'=>\Illuminate\Support\Facades\Crypt::encryptString('private evidence')]);
 $current=\App\Support\DatabaseBackup::snapshot();expect(\App\Support\DatabaseBackup::decode($current)['personnel_assignments'][0]['receipt_evidence_payload'])->not->toBeNull();
 try{\App\Support\DatabaseBackup::decode($backup);$this->fail('Older backups must not silently replace current evidence.');}catch(\Symfony\Component\HttpKernel\Exception\HttpException $e){expect($e->getMessage())->toContain('cannot replace current receipt evidence');}
});
it('rejects backups with partial or inconsistent receipt evidence columns',function(){
 $migration=require database_path('migrations/2026_12_05_000003_receipt_evidence_columns.php');$migration->up();$snapshot=\App\Support\DatabaseBackup::snapshot();$tables=json_decode(\Illuminate\Support\Facades\Crypt::decryptString($snapshot['encrypted']),true);
 unset($tables['personnel_assignments'][0]['receipt_evidence_revision']);$snapshot['encrypted']=\Illuminate\Support\Facades\Crypt::encryptString(json_encode($tables));
 try{\App\Support\DatabaseBackup::decode($snapshot);$this->fail('Partial columns must be rejected.');}catch(\Symfony\Component\HttpKernel\Exception\HttpException $e){expect($e->getMessage())->toContain('columns do not match');}
});
it('prevents newer backups from silently replacing different receipt evidence',function(){
 $migration=require database_path('migrations/2026_12_05_000003_receipt_evidence_columns.php');$migration->up();$before=\App\Support\DatabaseBackup::snapshot();DB::table('personnel_assignments')->where('id','queue:original')->update(['receipt_evidence_payload'=>\Illuminate\Support\Facades\Crypt::encryptString('new evidence'),'receipt_evidence_revision'=>1]);
 try{\App\Support\DatabaseBackup::decode($before);$this->fail('A newer backup must not silently erase later evidence.');}catch(\Symfony\Component\HttpKernel\Exception\HttpException $e){expect($e->getMessage())->toContain('would replace current receipt evidence');}
 expect(DB::table('personnel_assignments')->value('receipt_evidence_revision'))->toBe(1);
});
