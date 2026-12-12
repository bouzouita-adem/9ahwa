<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('saas_subscription_notices', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->restrictOnDelete();
            $table->foreignId('subscription_id')->constrained('restaurant_subscriptions')->restrictOnDelete();
            $table->uuid('request_id');
            $table->string('event_type', 40);
            $table->string('from_status', 16)->nullable();
            $table->string('to_status', 16);
            $table->timestamp('created_at');
            $table->unique(['restaurant_id', 'request_id'], 'saas_subscription_notices_request_unique');
            $table->index(['restaurant_id', 'id'], 'saas_subscription_notices_feed_idx');
        });
    }

    public function down(): void
    {
        throw new LogicException(
            'Subscription notice history is forward-only; preserve owner-visible lifecycle records.'
        );
    }
};
