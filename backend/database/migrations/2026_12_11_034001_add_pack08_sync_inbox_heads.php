<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sync_inbox_heads', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained('restaurant_branches')->restrictOnDelete();
            $table->string('aggregate_type', 80);
            $table->uuid('aggregate_uuid');
            $table->unsignedBigInteger('contiguous_version')->default(0);
            $table->timestamps();
            $table->unique(['branch_id', 'aggregate_type', 'aggregate_uuid'], 'sync_inbox_heads_aggregate_unique');
            $table->index(['restaurant_id', 'branch_id'], 'sync_inbox_heads_scope_idx');
        });
    }

    public function down(): void
    {
        throw new LogicException('Pack 08 inbox cursors are forward-only; preserve synchronization history.');
    }
};
