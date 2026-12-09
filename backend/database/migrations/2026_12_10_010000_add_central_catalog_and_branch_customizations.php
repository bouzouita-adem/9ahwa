<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('central_catalog_items', function (Blueprint $table): void {
            $table->id();
            $table->string('slug', 80)->unique();
            $table->string('name', 100);
            $table->text('description')->nullable();
            $table->string('station', 12)->default('kitchen');
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        Schema::table('menu_products', function (Blueprint $table): void {
            $table->foreignId('central_catalog_item_id')->nullable()->after('restaurant_id')
                ->constrained('central_catalog_items')->restrictOnDelete();
            $table->unique(['restaurant_id', 'central_catalog_item_id'], 'menu_products_central_import_unique');
        });

        Schema::create('branch_product_overrides', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('branch_id')->constrained('restaurant_branches')->restrictOnDelete();
            $table->foreignId('product_id')->constrained('menu_products')->restrictOnDelete();
            $table->string('name_override', 100)->nullable();
            $table->text('description_override')->nullable();
            $table->unsignedInteger('price_override_millimes')->nullable();
            $table->boolean('available_override')->nullable();
            $table->timestamps();
            $table->unique(['branch_id', 'product_id'], 'branch_product_override_unique');
            $table->index(['product_id', 'branch_id'], 'branch_product_override_product_idx');
        });
    }

    public function down(): void
    {
        throw new LogicException(
            'Central catalog and branch customizations are forward-only; preserve imported menu and branch policy history.'
        );
    }
};
