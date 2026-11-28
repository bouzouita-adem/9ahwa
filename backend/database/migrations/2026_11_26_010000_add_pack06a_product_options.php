<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('menu_product_options', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->restrictOnDelete();
            $table->foreignId('product_id')->constrained('menu_products')->restrictOnDelete();
            $table->string('name', 100);
            $table->unsignedInteger('price_delta_millimes')->default(0);
            $table->boolean('available')->default(true);
            $table->timestamps();
            $table->index(['restaurant_id', 'product_id', 'available'], 'menu_options_tenant_product_available_idx');
        });

        Schema::table('restaurant_order_items', function (Blueprint $table) {
            $table->json('selected_options')->nullable();
        });
    }

    public function down(): void
    {
        // Forward-only in practice: order snapshots are historical business records.
        // Refuse rollback rather than deleting customer order details.
        throw new RuntimeException('Pack 06A product-option migration is forward-only; preserve order snapshots.');
    }
};
