<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('restaurant_branches', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->restrictOnDelete();
            $table->string('name', 100);
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->unique(['restaurant_id', 'name'], 'restaurant_branches_name_unique');
        });

        foreach (['dining_tables', 'restaurant_orders', 'takeaway_orders'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table): void {
                $table->foreignId('branch_id')->nullable()->after('restaurant_id')
                    ->constrained('restaurant_branches')->restrictOnDelete();
            });
        }

        Schema::create('restaurant_printers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('restaurant_branches')->restrictOnDelete();
            $table->string('name', 100);
            $table->string('station', 12);
            $table->string('adapter', 24)->default('simulated');
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->index(['restaurant_id', 'branch_id', 'station', 'active'], 'restaurant_printers_scope_station_idx');
        });

        Schema::create('printer_routes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('restaurant_branches')->restrictOnDelete();
            $table->string('scope_key', 80);
            $table->string('match_key', 120);
            $table->string('selector_type', 12);
            $table->unsignedBigInteger('selector_id')->nullable();
            $table->string('station', 12);
            $table->foreignId('printer_id')->constrained('restaurant_printers')->restrictOnDelete();
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->unique(['restaurant_id', 'scope_key', 'match_key'], 'printer_routes_match_unique');
            $table->index(['restaurant_id', 'branch_id', 'active'], 'printer_routes_scope_active_idx');
        });

        Schema::create('print_jobs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('restaurant_branches')->restrictOnDelete();
            $table->foreignId('printer_id')->nullable()->constrained('restaurant_printers')->restrictOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('source_type', 16);
            $table->unsignedBigInteger('source_id')->nullable();
            $table->string('ticket_type', 16);
            $table->string('station', 12);
            $table->string('operation_key', 64)->unique('print_jobs_operation_unique');
            $table->string('status', 12)->default('queued');
            $table->json('payload');
            $table->unsignedTinyInteger('attempt_count')->default(0);
            $table->unsignedTinyInteger('max_attempts')->default(5);
            $table->string('last_error', 80)->nullable();
            $table->timestamp('processing_at')->nullable();
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamp('printed_at')->nullable();
            $table->timestamps();
            $table->index(['restaurant_id', 'status', 'id'], 'print_jobs_queue_idx');
            $table->index(['restaurant_id', 'source_type', 'source_id'], 'print_jobs_source_idx');
        });
    }

    public function down(): void
    {
        throw new LogicException('Pack 07 printer queue migration is forward-only; preserve queued and printed ticket records.');
    }
};
