<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('restaurants', function (Blueprint $table): void {
            $table->string('takeaway_payment_mode', 32)->default('pay_before_preparation');
            $table->unsignedBigInteger('takeaway_next_pickup_number')->default(1);
        });

        Schema::create('takeaway_orders', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('pickup_number');
            $table->uuid('request_id');
            $table->string('payload_hash', 64);
            $table->string('payment_mode', 32);
            $table->string('status', 24)->default('created');
            $table->unsignedBigInteger('total_millimes');
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('accepted_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('accepted_at')->nullable();
            $table->foreignId('preparing_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('preparing_at')->nullable();
            $table->foreignId('ready_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('ready_at')->nullable();
            $table->foreignId('handed_over_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('handed_over_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
            $table->unique(['restaurant_id', 'pickup_number'], 'takeaway_restaurant_pickup_unique');
            $table->unique(['restaurant_id', 'request_id'], 'takeaway_restaurant_request_unique');
            $table->index(['restaurant_id', 'status', 'created_at'], 'takeaway_restaurant_status_created_idx');
        });

        Schema::create('takeaway_order_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('takeaway_order_id')->constrained()->restrictOnDelete();
            $table->foreignId('product_id')->constrained('menu_products')->restrictOnDelete();
            $table->string('name', 120);
            $table->unsignedInteger('unit_millimes');
            $table->unsignedSmallInteger('quantity');
            $table->string('station', 12);
            $table->string('prep_status', 12)->default('pending');
            $table->json('selected_options')->nullable();
            $table->foreignId('preparing_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('preparing_at')->nullable();
            $table->foreignId('ready_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('ready_at')->nullable();
            $table->timestamps();
            $table->index(['takeaway_order_id', 'station', 'prep_status'], 'takeaway_items_prep_idx');
        });

        Schema::table('table_payments', function (Blueprint $table): void {
            $table->unsignedBigInteger('table_id')->nullable()->change();
            $table->uuid('visit_id')->nullable()->change();
            $table->foreignId('takeaway_order_id')->nullable()->constrained('takeaway_orders')->restrictOnDelete();
            $table->index(['restaurant_id', 'takeaway_order_id'], 'table_payments_takeaway_idx');
        });
    }

    public function down(): void
    {
        throw new LogicException(
            'Pack 06B migration is forward-only; preserve takeaway orders and financial payment history.'
        );
    }
};
