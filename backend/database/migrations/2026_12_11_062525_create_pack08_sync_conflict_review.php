<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sync_inbox_events', function (Blueprint $table): void {
            $table->dropUnique('sync_inbox_aggregate_version_unique');
            $table->index(
                ['branch_id', 'aggregate_type', 'aggregate_uuid', 'aggregate_version'],
                'sync_inbox_aggregate_version_idx',
            );
        });

        Schema::table('sync_inbox_heads', function (Blueprint $table): void {
            $table->boolean('requires_review')->default(false);
        });

        Schema::create('sync_branch_approvers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained('restaurant_branches')->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('assigned_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['branch_id', 'user_id'], 'sync_branch_approver_unique');
            $table->index(['restaurant_id', 'user_id'], 'sync_branch_approver_user_scope_idx');
        });

        Schema::create('sync_inbox_conflicts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained('restaurant_branches')->restrictOnDelete();
            $table->foreignId('inbox_event_id')->unique()->constrained('sync_inbox_events')->restrictOnDelete();
            $table->unsignedBigInteger('observed_version');
            $table->string('status', 12)->default('pending');
            $table->unsignedBigInteger('resolved_version')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
            $table->index(['restaurant_id', 'branch_id', 'status', 'created_at'], 'sync_inbox_conflict_queue_idx');
        });

        Schema::create('sync_conflict_decisions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('conflict_id')->unique()->constrained('sync_inbox_conflicts')->restrictOnDelete();
            $table->foreignId('restaurant_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained('restaurant_branches')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->uuid('event_uuid');
            $table->string('decision', 12);
            $table->unsignedBigInteger('reviewed_version');
            $table->unsignedBigInteger('resolved_version')->nullable();
            $table->timestamp('decided_at');
            $table->index(['restaurant_id', 'branch_id', 'decided_at'], 'sync_conflict_decision_scope_idx');
        });
    }

    public function down(): void
    {
        throw new LogicException('Pack 08 conflict decisions and synchronization history are forward-only.');
    }
};
