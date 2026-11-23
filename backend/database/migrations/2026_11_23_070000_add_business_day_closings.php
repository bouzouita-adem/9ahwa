<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('restaurants', function (Blueprint $table) {
            // Business day runs from cutoff on date D to cutoff on date D+1 (local).
            $table->string('closing_cutoff_time', 5)->default('04:00');
        });

        Schema::create('business_day_closures', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->restrictOnDelete();
            $table->date('business_date');
            $table->uuid('request_id');
            $table->dateTime('starts_at_utc');
            $table->dateTime('ends_at_utc');
            $table->string('cutoff_time', 5);
            $table->string('timezone', 40)->default('Africa/Tunis');
            $table->json('snapshot');
            $table->json('counts');
            $table->text('discrepancy_reason')->nullable();
            $table->string('snapshot_sha256', 64);
            $table->foreignId('closed_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['restaurant_id', 'business_date']);
            $table->unique(['restaurant_id', 'request_id']);
            $table->index(['restaurant_id', 'created_at']);
        });

        Schema::create('business_day_audit_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('event_type', 48);
            $table->json('details');
            $table->timestamp('created_at');
            $table->index(['restaurant_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('business_day_audit_events');
        Schema::dropIfExists('business_day_closures');
        Schema::table('restaurants', fn (Blueprint $table) => $table->dropColumn('closing_cutoff_time'));
    }
};
