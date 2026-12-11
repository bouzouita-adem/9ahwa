<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('restaurant_group_owners', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('group_id')->constrained('restaurant_groups')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('assigned_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['group_id', 'user_id'], 'restaurant_group_owner_unique');
            $table->index(['group_id', 'created_at'], 'restaurant_group_owner_scope_idx');
        });

        Schema::create('restaurant_group_owner_invitations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('group_id')->constrained('restaurant_groups')->restrictOnDelete();
            $table->string('email', 255);
            $table->char('token_hash', 64)->unique();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('expires_at');
            $table->timestamp('accepted_at')->nullable();
            $table->foreignId('accepted_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
            $table->index(['group_id', 'email', 'expires_at'], 'group_owner_invite_lookup_idx');
        });

        Schema::table('sync_devices', function (Blueprint $table): void {
            $table->uuid('installation_uuid')->nullable()->unique();
        });

        Schema::create('sync_cloud_enrollments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('group_id')->constrained('restaurant_groups')->restrictOnDelete();
            $table->foreignId('restaurant_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained('restaurant_branches')->restrictOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->char('code_hash', 64)->unique();
            $table->uuid('installation_uuid')->nullable()->unique();
            $table->char('device_token_hash', 64)->nullable()->unique();
            $table->longText('device_token_ciphertext')->nullable();
            $table->char('registration_payload_hash', 64)->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
            $table->index(['group_id', 'restaurant_id', 'branch_id', 'expires_at'], 'sync_cloud_enrollment_scope_idx');
        });

        Schema::create('sync_installation_secrets', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('branch_id')->unique()->constrained('restaurant_branches')->restrictOnDelete();
            $table->uuid('installation_uuid')->unique();
            $table->text('cloud_url');
            $table->longText('device_token_ciphertext');
            $table->timestamps();
        });

        Schema::create('sync_enrollment_attempts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('branch_id')->unique()->constrained('restaurant_branches')->restrictOnDelete();
            $table->char('code_hash', 64);
            $table->text('cloud_url');
            $table->longText('branch_key_ring_ciphertext');
            $table->string('status', 16)->default('pending');
            $table->uuid('installation_uuid')->nullable()->unique();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        throw new LogicException('Pack 08 Group Owner identity and invitation history are forward-only.');
    }
};
