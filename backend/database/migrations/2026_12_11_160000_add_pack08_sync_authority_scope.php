<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sync_outbox_events', function (Blueprint $table): void {
            $table->string('authority_scope', 16)->default('branch');
            $table->char('request_payload_hash', 64)->nullable();
            $table->index(['branch_id', 'authority_scope', 'status', 'id'], 'sync_outbox_authority_dispatch_idx');
        });

        Schema::table('sync_inbox_events', function (Blueprint $table): void {
            $table->string('authority_scope', 16)->default('branch');
        });
    }

    public function down(): void
    {
        throw new LogicException('Pack 08 event authority metadata is forward-only; preserve synchronization history.');
    }
};
