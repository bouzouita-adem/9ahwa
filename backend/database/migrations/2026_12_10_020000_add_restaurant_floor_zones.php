<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('table_zones', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('restaurant_branches')->restrictOnDelete();
            $table->string('name', 80);
            $table->string('color', 7)->default('#176b58');
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->unique(['restaurant_id', 'name'], 'table_zones_restaurant_name_unique');
            $table->index(['restaurant_id', 'branch_id', 'active'], 'table_zones_scope_idx');
        });

        Schema::table('dining_tables', function (Blueprint $table): void {
            $table->foreignId('zone_id')->nullable()->after('branch_id')
                ->constrained('table_zones')->nullOnDelete();
            $table->unsignedTinyInteger('layout_x')->nullable()->after('zone_id');
            $table->unsignedTinyInteger('layout_y')->nullable()->after('layout_x');
            $table->index(['restaurant_id', 'zone_id'], 'dining_tables_zone_scope_idx');
        });
    }

    public function down(): void
    {
        throw new LogicException(
            'Restaurant floor zones are forward-only; keep the table layout history during rollback.'
        );
    }
};
