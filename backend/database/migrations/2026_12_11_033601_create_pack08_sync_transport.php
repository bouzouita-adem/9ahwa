<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['restaurants', 'restaurant_branches', 'menu_products', 'branch_product_overrides'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table): void {
                $table->uuid('sync_uuid')->nullable()->unique();
            });
        }

        Schema::table('branch_product_overrides', function (Blueprint $table): void {
            $table->unsignedBigInteger('sync_version')->default(1);
        });

        foreach (['restaurants', 'restaurant_branches', 'menu_products', 'branch_product_overrides'] as $tableName) {
            DB::table($tableName)->whereNull('sync_uuid')->orderBy('id')->chunkById(500, function ($rows) use ($tableName): void {
                foreach ($rows as $row) {
                    DB::table($tableName)->where('id', $row->id)->update(['sync_uuid' => (string) Str::uuid()]);
                }
            });
        }

        Schema::create('sync_branch_keys', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained('restaurant_branches')->restrictOnDelete();
            $table->foreignId('active_branch_id')->nullable()->constrained('restaurant_branches')->restrictOnDelete();
            $table->unsignedInteger('key_version');
            $table->longText('wrapped_key');
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->unique(['branch_id', 'key_version'], 'sync_branch_keys_version_unique');
            $table->unique('active_branch_id', 'sync_branch_keys_active_branch_unique');
            $table->index(['restaurant_id', 'branch_id', 'active'], 'sync_branch_keys_scope_active_idx');
        });

        Schema::create('sync_devices', function (Blueprint $table): void {
            $table->id();
            $table->uuid('device_uuid')->unique();
            $table->foreignId('restaurant_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained('restaurant_branches')->restrictOnDelete();
            $table->foreignId('authority_branch_id')->nullable()->constrained('restaurant_branches')->restrictOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->char('token_hash', 64)->unique();
            $table->string('status', 12)->default('active');
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();
            $table->index(['restaurant_id', 'branch_id', 'status'], 'sync_devices_scope_status_idx');
            $table->unique('authority_branch_id', 'sync_devices_single_authority_branch_unique');
        });

        Schema::create('sync_security_events', function (Blueprint $table): void {
            $table->id();
            $table->uuid('event_uuid')->unique();
            $table->foreignId('restaurant_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained('restaurant_branches')->restrictOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->uuid('device_uuid')->nullable();
            $table->string('event_type', 40);
            $table->timestamp('occurred_at');
            $table->timestamps();
            $table->index(['restaurant_id', 'branch_id', 'occurred_at'], 'sync_security_scope_time_idx');
        });

        Schema::create('sync_outbox_events', function (Blueprint $table): void {
            $table->id();
            $table->uuid('event_uuid')->unique();
            $table->uuid('idempotency_key')->unique();
            $table->string('event_type', 80);
            $table->unsignedSmallInteger('schema_version');
            $table->foreignId('restaurant_id')->constrained()->restrictOnDelete();
            $table->uuid('restaurant_uuid');
            $table->foreignId('branch_id')->constrained('restaurant_branches')->restrictOnDelete();
            $table->uuid('branch_uuid');
            $table->foreignId('actor_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('aggregate_type', 80);
            $table->uuid('aggregate_uuid');
            $table->unsignedBigInteger('base_version');
            $table->unsignedBigInteger('aggregate_version');
            $table->unsignedInteger('key_version');
            $table->string('nonce', 64);
            $table->longText('payload_ciphertext');
            $table->char('payload_hash', 64);
            $table->string('status', 12)->default('pending');
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamp('acknowledged_at')->nullable();
            $table->string('last_error_code', 48)->nullable();
            $table->timestamps();
            $table->unique(['branch_id', 'aggregate_type', 'aggregate_uuid', 'aggregate_version'], 'sync_outbox_aggregate_version_unique');
            $table->index(['branch_id', 'status', 'next_attempt_at', 'id'], 'sync_outbox_dispatch_idx');
        });

        Schema::create('sync_inbox_events', function (Blueprint $table): void {
            $table->id();
            $table->uuid('event_uuid')->unique();
            $table->uuid('idempotency_key')->unique();
            $table->string('event_type', 80);
            $table->unsignedSmallInteger('schema_version');
            $table->foreignId('restaurant_id')->constrained()->restrictOnDelete();
            $table->uuid('restaurant_uuid');
            $table->foreignId('branch_id')->constrained('restaurant_branches')->restrictOnDelete();
            $table->uuid('branch_uuid');
            $table->string('aggregate_type', 80);
            $table->uuid('aggregate_uuid');
            $table->unsignedBigInteger('base_version');
            $table->unsignedBigInteger('aggregate_version');
            $table->unsignedInteger('key_version');
            $table->string('nonce', 64);
            $table->longText('payload_ciphertext');
            $table->char('payload_hash', 64);
            $table->string('status', 16)->default('received');
            $table->timestamp('received_at');
            $table->timestamps();
            $table->unique(['branch_id', 'aggregate_type', 'aggregate_uuid', 'aggregate_version'], 'sync_inbox_aggregate_version_unique');
            $table->index(['restaurant_id', 'branch_id', 'received_at'], 'sync_inbox_scope_received_idx');
        });
    }

    public function down(): void
    {
        throw new LogicException('Pack 08 sync transport is forward-only; preserve durable outbox, inbox, and acknowledgement history.');
    }
};
