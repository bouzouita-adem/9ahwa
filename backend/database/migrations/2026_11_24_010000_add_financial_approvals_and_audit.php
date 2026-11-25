<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('approval_pin_hash')->nullable();
        });

        Schema::table('restaurants', function (Blueprint $table) {
            // All expenses, withdrawals, and transfers require a second approver by default.
            $table->unsignedBigInteger('financial_approval_threshold_millimes')->default(0);
        });

        Schema::table('cash_movements', function (Blueprint $table) {
            $table->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
        });

        Schema::create('financial_audit_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('approver_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('event_type', 48);
            $table->string('subject_type', 48)->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->uuid('request_id')->nullable();
            $table->string('operation_key', 64)->nullable();
            $table->unsignedBigInteger('amount_millimes')->nullable();
            $table->json('details');
            $table->timestamp('created_at');
            $table->unique(['restaurant_id', 'operation_key']);
            $table->index(['restaurant_id', 'created_at']);
            $table->index(['restaurant_id', 'event_type', 'created_at']);
        });
    }

    public function down(): void
    {
        throw new \LogicException(
            'This financial audit migration is forward-only. Use a reviewed follow-up migration; do not roll it back.'
        );
    }
};
