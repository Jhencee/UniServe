<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('confidential_file_requests')) Schema::create('confidential_file_requests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->char('file_id', 64);
            $table->string('source_type', 30);
            $table->string('record_id', 80);
            $table->string('file_slot', 120);
            $table->char('file_version', 64);
            $table->char('eligibility_version', 64);
            $table->string('case_id', 80)->index();
            $table->string('service_key', 100);
            $table->string('file_name', 200);
            $table->string('mime_type', 150)->nullable();
            $table->unsignedBigInteger('file_size')->default(0);
            $table->string('reference', 100)->nullable();
            $table->string('service_name', 150)->nullable();
            $table->string('requester_id', 20)->index();
            $table->char('session_hash', 64);
            $table->text('reason');
            $table->string('status', 30)->default('Pending Approval');
            $table->char('pending_key', 64)->nullable()->unique();
            $table->string('decision_by', 20)->nullable();
            $table->timestamp('decision_at')->nullable();
            $table->text('decision_reason')->nullable();
            $table->unsignedSmallInteger('duration_minutes')->nullable();
            $table->timestamps();

            $table->index(['requester_id', 'file_id', 'status']);
            $table->index(['status', 'created_at']);
        });

        if (!Schema::hasTable('confidential_file_permissions')) Schema::create('confidential_file_permissions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('request_id');
            $table->string('requester_id', 20);
            $table->char('file_id', 64);
            $table->char('file_version', 64);
            $table->char('eligibility_version', 64);
            $table->char('session_hash', 64);
            $table->boolean('allow_download')->default(false);
            $table->string('approved_by', 20);
            // DATETIME avoids MariaDB 10.4 assigning an invalid implicit default
            // to a second non-null TIMESTAMP column in strict mode.
            $table->dateTime('approved_at');
            $table->dateTime('expires_at');
            $table->timestamp('revoked_at')->nullable();
            $table->text('revocation_reason')->nullable();
            $table->timestamp('expired_audited_at')->nullable();
            $table->timestamps();

            // Preserve authorization history if an administrator ever attempts to remove a request.
            $table->foreign('request_id')->references('id')->on('confidential_file_requests')->restrictOnDelete();
        });

        // Short explicit names stay below MariaDB's 64-character identifier cap.
        // These checks also let the migration resume after a DDL statement fails;
        // the new tables and records are never dropped or recreated on retry.
        $this->ensureIndex('confidential_file_permissions', 'cfp_request_unique', ['request_id'], true);
        $this->ensureIndex('confidential_file_permissions', 'cfp_requester_idx', ['requester_id']);
        $this->ensureIndex('confidential_file_permissions', 'cfp_expires_idx', ['expires_at']);
        $this->ensureIndex('confidential_file_permissions', 'cfp_requester_file_expiry_idx', ['requester_id', 'file_id', 'expires_at']);
        $this->ensureIndex('confidential_file_permissions', 'cfp_approver_revoked_idx', ['approved_by', 'revoked_at']);
    }

    private function ensureIndex(string $tableName, string $indexName, array $columns, bool $unique = false): void
    {
        $exists = DB::table('information_schema.statistics')
            ->where('table_schema', DB::getDatabaseName())
            ->where('table_name', $tableName)
            ->where('index_name', $indexName)
            ->exists();
        if ($exists) return;

        Schema::table($tableName, function (Blueprint $table) use ($columns, $indexName, $unique) {
            if ($unique) $table->unique($columns, $indexName);
            else $table->index($columns, $indexName);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('confidential_file_permissions');
        Schema::dropIfExists('confidential_file_requests');
    }
};
