<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('menu_product_option_groups', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->restrictOnDelete();
            $table->foreignId('product_id')->constrained('menu_products')->restrictOnDelete();
            $table->string('name', 100);
            $table->string('selection_mode', 12)->default('multiple');
            $table->unsignedTinyInteger('min_selections')->default(0);
            $table->unsignedTinyInteger('max_selections')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
            $table->unique(['restaurant_id', 'product_id', 'name'], 'menu_option_groups_name_unique');
            $table->index(['restaurant_id', 'product_id', 'sort_order'], 'menu_option_groups_product_order_idx');
        });

        Schema::table('menu_product_options', function (Blueprint $table): void {
            $table->foreignId('group_id')->nullable()->after('product_id')
                ->constrained('menu_product_option_groups')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        throw new LogicException(
            'Pack 06C product-option group migration is forward-only; preserve order option history.'
        );
    }
};
