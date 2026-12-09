<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('restaurant_groups', function (Blueprint $table): void {
            $table->id();
            $table->string('slug', 80)->unique();
            $table->string('name', 120);
            $table->timestamps();
        });

        Schema::table('restaurants', function (Blueprint $table): void {
            $table->foreignId('group_id')->nullable()->constrained('restaurant_groups')->nullOnDelete();
        });

        Schema::create('subscription_plans', function (Blueprint $table): void {
            $table->id();
            $table->string('slug', 40)->unique();
            $table->string('name', 80);
            $table->string('description', 255)->nullable();
            $table->unsignedBigInteger('base_price_millimes')->nullable();
            $table->json('feature_flags');
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        Schema::create('restaurant_subscriptions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('restaurant_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('plan_id')->nullable()->constrained('subscription_plans')->restrictOnDelete();
            $table->unsignedBigInteger('custom_price_millimes')->nullable();
            $table->json('feature_overrides')->nullable();
            $table->string('status', 16)->default('trial');
            $table->timestamp('trial_ends_at')->nullable();
            $table->timestamp('period_starts_at')->nullable();
            $table->timestamp('period_ends_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->index(['status', 'trial_ends_at'], 'restaurant_subscriptions_trial_idx');
            $table->index(['status', 'period_ends_at'], 'restaurant_subscriptions_period_idx');
        });

        Schema::create('saas_admin_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('actor_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('restaurant_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('target_type', 20);
            $table->unsignedBigInteger('target_id');
            $table->string('event_type', 40);
            $table->uuid('request_id')->nullable();
            $table->char('payload_hash', 64)->nullable();
            $table->json('before_state')->nullable();
            $table->json('after_state')->nullable();
            $table->timestamp('created_at');
            $table->unique(['restaurant_id', 'request_id'], 'saas_admin_events_request_unique');
            $table->index(['restaurant_id', 'created_at'], 'saas_admin_events_restaurant_time_idx');
            $table->index(['target_type', 'target_id', 'created_at'], 'saas_admin_events_target_time_idx');
        });

        // Tiers are names only: no prices or entitlements are invented here.
        $now = now();
        foreach ([['basic', 'Basic'], ['pro', 'Pro'], ['premium', 'Premium']] as [$slug, $name]) {
            DB::table('subscription_plans')->insert([
                'slug' => $slug, 'name' => $name, 'description' => null,
                'base_price_millimes' => null, 'feature_flags' => json_encode((object) [], JSON_THROW_ON_ERROR),
                'active' => true, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        throw new LogicException(
            'SaaS subscription history is forward-only; preserve plan and lifecycle audit records.'
        );
    }
};
