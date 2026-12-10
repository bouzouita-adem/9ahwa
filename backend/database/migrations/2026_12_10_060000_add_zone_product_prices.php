<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('table_zone_product_prices', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('zone_id')->constrained('table_zones')->restrictOnDelete();
            $table->foreignId('product_id')->constrained('menu_products')->restrictOnDelete();
            $table->unsignedInteger('price_millimes');
            $table->timestamps();
            $table->unique(['zone_id', 'product_id'], 'zone_product_price_unique');
            $table->index(['product_id', 'zone_id'], 'zone_product_price_product_idx');
        });
    }

    public function down(): void
    {
        throw new LogicException(
            'Zone product prices are forward-only; preserve configured restaurant pricing history.'
        );
    }
};
