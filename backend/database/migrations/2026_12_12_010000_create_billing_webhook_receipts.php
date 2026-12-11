<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('billing_webhook_receipts', function (Blueprint $table): void {
            $table->id();
            $table->string('provider_id', 40);
            $table->char('provider_event_hash', 64);
            $table->string('event_type', 40);
            $table->char('payload_hash', 64);
            $table->string('status', 24)->default('review_required');
            $table->timestamp('received_at');
            $table->unique(['provider_id', 'provider_event_hash'], 'billing_webhook_provider_event_unique');
            $table->index(['status', 'received_at'], 'billing_webhook_review_idx');
            $table->index('payload_hash', 'billing_webhook_payload_hash_idx');
        });
    }

    public function down(): void
    {
        throw new LogicException('Billing webhook receipts are forward-only; preserve provider idempotency history.');
    }
};
