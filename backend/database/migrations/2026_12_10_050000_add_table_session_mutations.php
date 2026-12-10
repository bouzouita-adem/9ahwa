<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('table_session_operations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('source_table_id')->constrained('dining_tables')->restrictOnDelete();
            $table->foreignId('destination_table_id')->constrained('dining_tables')->restrictOnDelete();
            $table->string('operation', 12);
            $table->uuid('request_id');
            $table->char('request_fingerprint', 64);
            $table->uuid('source_visit_id');
            $table->uuid('destination_prior_visit_id')->nullable();
            $table->uuid('result_visit_id');
            // The new customer PIN is encrypted at rest solely so an identical,
            // authenticated idempotent retry can replay the original result.
            $table->text('encrypted_pin');
            $table->timestamp('expires_at');
            $table->timestamp('created_at');
            $table->unique(['restaurant_id', 'request_id'], 'table_session_request_unique');
            $table->unique(['restaurant_id', 'result_visit_id'], 'table_session_result_visit_unique');
            $table->index(['restaurant_id', 'source_table_id', 'created_at'], 'table_session_source_idx');
            $table->index(['restaurant_id', 'destination_table_id', 'created_at'], 'table_session_destination_idx');
        });
    }

    public function down(): void
    {
        throw new LogicException(
            'Table session mutation records are forward-only; preserve authorization and idempotency history.'
        );
    }
};
