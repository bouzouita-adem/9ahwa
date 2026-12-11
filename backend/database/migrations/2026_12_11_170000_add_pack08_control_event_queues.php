<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sync_control_outbox_events', function (Blueprint $table): void {
            $table->id();
            $table->uuid('event_uuid')->unique();
            $table->foreignId('restaurant_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained('restaurant_branches')->restrictOnDelete();
            $table->uuid('installation_uuid');
            $table->string('event_type', 40);
            $table->longText('payload_ciphertext');
            $table->char('payload_hash', 64);
            $table->string('status', 12)->default('pending');
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamp('acknowledged_at')->nullable();
            $table->string('last_error_code', 48)->nullable();
            $table->timestamps();
            $table->unique(['branch_id', 'installation_uuid', 'event_type', 'payload_hash'],
                'sync_control_outbox_idempotency_unique');
            $table->index(['branch_id', 'status', 'next_attempt_at', 'id'], 'sync_control_outbox_dispatch_idx');
        });

        Schema::create('sync_control_inbox_events', function (Blueprint $table): void {
            $table->id();
            $table->uuid('event_uuid')->unique();
            $table->foreignId('restaurant_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained('restaurant_branches')->restrictOnDelete();
            $table->uuid('installation_uuid');
            $table->string('event_type', 40);
            $table->char('payload_hash', 64);
            $table->timestamp('processed_at');
            $table->timestamps();
            $table->index(['restaurant_id', 'branch_id', 'processed_at'], 'sync_control_inbox_scope_time_idx');
        });
    }

    public function down(): void
    {
        throw new LogicException('Pack 08 control-plane synchronization history is forward-only.');
    }
};
