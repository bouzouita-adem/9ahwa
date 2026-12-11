<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('restaurant_printers', function (Blueprint $table): void {
            $table->string('host', 45)->nullable();
        });
        Schema::table('print_jobs', function (Blueprint $table): void {
            $table->timestamp('sent_at')->nullable();
        });
        Schema::create('printer_audit_events', function (Blueprint $table): void {
            $table->id();
            $table->uuid('event_uuid')->unique('printer_audit_event_uuid_unique');
            $table->foreignId('restaurant_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('restaurant_branches')->restrictOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('printer_id')->nullable()->constrained('restaurant_printers')->nullOnDelete();
            $table->foreignId('print_job_id')->nullable()->constrained('print_jobs')->nullOnDelete();
            $table->string('event_type', 40);
            $table->json('details');
            $table->timestamp('created_at');
            $table->index(['restaurant_id', 'created_at'], 'printer_audit_restaurant_created_idx');
            $table->index(['restaurant_id', 'event_type', 'created_at'], 'printer_audit_type_created_idx');
        });
    }

    public function down(): void
    {
        throw new LogicException('Guarded printer migration is forward-only; preserve delivery and audit history.');
    }
};
