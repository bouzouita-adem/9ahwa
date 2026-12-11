<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sync_financial_sequences', function (Blueprint $table): void {
            $table->uuid('watermark_report_uuid')->nullable();
            $table->unsignedBigInteger('watermark_acknowledged_sequence')->default(0);
            $table->unsignedInteger('watermark_attempts')->default(0);
            $table->timestamp('watermark_next_attempt_at')->nullable();
            $table->timestamp('watermark_acknowledged_at')->nullable();
            $table->string('watermark_last_error_code', 48)->nullable();
        });

        Schema::create('sync_financial_branch_watermarks', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id');
            $table->uuid('installation_uuid');
            $table->uuid('report_uuid')->unique();
            $table->unsignedBigInteger('reported_sequence');
            $table->timestamp('reported_at');
            $table->timestamp('received_at');
            $table->timestamps();
            $table->unique('branch_id', 'sync_financial_watermark_branch_uq');
            $table->foreign(['restaurant_id', 'branch_id'], 'sync_financial_watermark_branch_fk')
                ->references(['restaurant_id', 'id'])->on('restaurant_branches')->restrictOnDelete();
            $table->index(['restaurant_id', 'received_at'], 'sync_financial_watermark_received_idx');
        });
    }

    public function down(): void
    {
        throw new LogicException('Pack 08 financial watermark history is forward-only.');
    }
};
