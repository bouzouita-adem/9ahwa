<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('table_reservations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->restrictOnDelete();
            $table->foreignId('table_id')->constrained('dining_tables')->restrictOnDelete();
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->unsignedSmallInteger('party_size');
            $table->string('status', 12)->default('booked');
            $table->uuid('request_id');
            $table->string('request_fingerprint', 64);
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
            $table->unique(['restaurant_id', 'request_id'], 'table_reservation_request_unique');
            $table->index(['table_id', 'status', 'starts_at', 'ends_at'], 'table_reservation_table_window_idx');
            $table->index(['restaurant_id', 'starts_at'], 'table_reservation_restaurant_start_idx');
        });
    }

    public function down(): void
    {
        throw new LogicException(
            'Manual table reservations are forward-only; preserve reservation and cancellation history.'
        );
    }
};
