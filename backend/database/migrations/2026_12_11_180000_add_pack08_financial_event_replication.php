<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('financial_audit_events', function (Blueprint $table): void {
            $table->unique(['restaurant_id', 'id'], 'financial_audit_restaurant_id_id_uq');
        });

        Schema::table('restaurant_branches', function (Blueprint $table): void {
            $table->unique(['restaurant_id', 'id'], 'restaurant_branches_restaurant_id_id_uq');
        });

        Schema::table('cash_drawers', function (Blueprint $table): void {
            // Legacy drawers remain unassigned. No existing financial history is inferred.
            $table->foreignId('branch_id')->nullable();
            $table->foreign(['restaurant_id', 'branch_id'], 'cash_drawers_restaurant_branch_fk')
                ->references(['restaurant_id', 'id'])->on('restaurant_branches')->restrictOnDelete();
            $table->index(['restaurant_id', 'branch_id', 'active'], 'cash_drawers_branch_active_idx');
        });

        Schema::create('sync_financial_sequences', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id');
            $table->unsignedBigInteger('last_sequence')->default(0);
            $table->timestamps();
            $table->unique('branch_id', 'sync_financial_sequence_branch_uq');
            $table->foreign(['restaurant_id', 'branch_id'], 'sync_financial_sequence_branch_fk')
                ->references(['restaurant_id', 'id'])->on('restaurant_branches')->restrictOnDelete();
        });

        Schema::create('sync_financial_outbox_events', function (Blueprint $table): void {
            $table->id();
            $table->uuid('event_uuid')->unique();
            $table->uuid('idempotency_key')->unique();
            $table->foreignId('restaurant_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id');
            $table->uuid('restaurant_uuid');
            $table->uuid('branch_uuid');
            $table->unsignedBigInteger('source_audit_event_id');
            $table->unsignedBigInteger('branch_sequence');
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->unsignedSmallInteger('schema_version')->default(1);
            $table->unsignedInteger('key_version');
            $table->string('nonce', 64);
            $table->longText('payload_ciphertext');
            $table->char('payload_hash', 64);
            $table->string('status', 12)->default('pending');
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamp('acknowledged_at')->nullable();
            $table->string('last_error_code', 48)->nullable();
            $table->timestamps();
            $table->unique(['branch_id', 'source_audit_event_id'], 'sync_financial_outbox_source_uq');
            $table->unique(['branch_id', 'branch_sequence'], 'sync_financial_outbox_sequence_uq');
            $table->foreign(['restaurant_id', 'branch_id'], 'sync_financial_outbox_branch_fk')
                ->references(['restaurant_id', 'id'])->on('restaurant_branches')->restrictOnDelete();
            $table->foreign(['restaurant_id', 'source_audit_event_id'], 'sync_financial_outbox_audit_fk')
                ->references(['restaurant_id', 'id'])->on('financial_audit_events')->restrictOnDelete();
            $table->index(['branch_id', 'status', 'next_attempt_at', 'id'], 'sync_financial_outbox_dispatch_idx');
        });

        Schema::create('sync_financial_event_ledger', function (Blueprint $table): void {
            $table->id();
            $table->uuid('event_uuid')->unique();
            $table->uuid('idempotency_key')->unique();
            $table->foreignId('restaurant_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id');
            $table->uuid('restaurant_uuid');
            $table->uuid('branch_uuid');
            $table->unsignedBigInteger('branch_sequence');
            $table->unsignedBigInteger('source_audit_event_id');
            $table->string('financial_type', 32);
            $table->unsignedSmallInteger('schema_version');
            $table->unsignedInteger('key_version');
            $table->string('nonce', 64);
            $table->longText('payload_ciphertext');
            $table->char('payload_hash', 64);
            $table->timestamp('received_at');
            $table->timestamps();
            $table->unique(['branch_id', 'branch_sequence'], 'sync_financial_ledger_sequence_uq');
            $table->unique(['branch_id', 'source_audit_event_id'], 'sync_financial_ledger_source_uq');
            $table->foreign(['restaurant_id', 'branch_id'], 'sync_financial_ledger_branch_fk')
                ->references(['restaurant_id', 'id'])->on('restaurant_branches')->restrictOnDelete();
            $table->index(['restaurant_id', 'financial_type', 'branch_id'], 'sync_financial_ledger_type_idx');
        });

        $this->installImmutableLedgerTriggers();
    }

    private function installImmutableLedgerTriggers(): void
    {
        $driver = DB::getDriverName();
        if ($driver === 'sqlite') {
            DB::unprepared("CREATE TRIGGER sync_financial_ledger_no_update BEFORE UPDATE ON sync_financial_event_ledger
                BEGIN SELECT RAISE(ABORT, 'Financial sync ledger is append-only'); END");
            DB::unprepared("CREATE TRIGGER sync_financial_ledger_no_delete BEFORE DELETE ON sync_financial_event_ledger
                BEGIN SELECT RAISE(ABORT, 'Financial sync ledger is append-only'); END");

            return;
        }

        if ($driver === 'mysql') {
            DB::unprepared("CREATE TRIGGER sync_financial_ledger_no_update BEFORE UPDATE ON sync_financial_event_ledger
                FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Financial sync ledger is append-only'");
            DB::unprepared("CREATE TRIGGER sync_financial_ledger_no_delete BEFORE DELETE ON sync_financial_event_ledger
                FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Financial sync ledger is append-only'");

            return;
        }

        throw new LogicException('Pack 08 financial replication requires SQLite or MySQL-compatible triggers.');
    }

    public function down(): void
    {
        throw new LogicException('Pack 08 financial events are immutable; this migration is forward-only.');
    }
};
