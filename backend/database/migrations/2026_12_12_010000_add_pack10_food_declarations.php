<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('menu_products', function (Blueprint $table): void {
            $table->json('food_information')->nullable();
            $table->json('allergen_declarations')->nullable();
        });

        Schema::table('menu_product_options', function (Blueprint $table): void {
            $table->json('food_information')->nullable();
            $table->json('allergen_declarations')->nullable();
        });

        Schema::table('restaurant_order_items', function (Blueprint $table): void {
            $table->json('food_declarations_snapshot')->nullable();
        });

        Schema::table('takeaway_order_items', function (Blueprint $table): void {
            $table->json('food_declarations_snapshot')->nullable();
        });
    }

    public function down(): void
    {
        throw new LogicException(
            'Pack 10 food-declaration migration is forward-only; preserve order snapshots.'
        );
    }
};
