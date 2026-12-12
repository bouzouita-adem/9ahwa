<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('saas_offline_license_grants', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained('restaurant_branches')->restrictOnDelete();
            $table->uuid('installation_uuid');
            $table->uuid('device_uuid');
            $table->uuid('grant_uuid');
            $table->string('record_type', 12);
            $table->uuid('request_id');
            $table->char('request_payload_hash', 64);
            $table->char('token_hash', 64);
            $table->longText('token_ciphertext');
            $table->timestamp('issued_at');
            $table->timestamp('expires_at');
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
            $table->unique(['restaurant_id', 'request_id', 'record_type'], 'saas_license_request_type_unique');
            // The cloud issue record and branch installation record share the signed grant JTI.
            $table->unique(['grant_uuid', 'record_type'], 'saas_license_grant_type_unique');
            $table->index(['restaurant_id', 'branch_id', 'installation_uuid', 'expires_at'],
                'saas_license_scope_expiry_idx');
            $table->index(['installation_uuid', 'revoked_at', 'expires_at'], 'saas_license_install_active_idx');
        });

        Schema::create('saas_license_signing_keys', function (Blueprint $table): void {
            $table->id();
            $table->string('key_id', 100)->unique();
            $table->char('public_key_fingerprint', 64);
            $table->timestamp('first_observed_at');
            $table->timestamp('last_observed_at');
            $table->timestamps();
        });

        Schema::create('saas_license_refresh_states', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->unique()->constrained('restaurant_branches')->restrictOnDelete();
            $table->uuid('installation_uuid')->unique();
            $table->uuid('request_id');
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamp('locked_until')->nullable();
            $table->timestamp('last_succeeded_at')->nullable();
            $table->string('last_error_code', 32)->nullable();
            $table->timestamps();
            $table->index(['next_attempt_at', 'id'], 'saas_license_refresh_due_idx');
        });
    }

    public function down(): void
    {
        throw new LogicException(
            'Offline license grants, key observations, and refresh history are forward-only; preserve issuance and retry evidence.'
        );
    }
};
