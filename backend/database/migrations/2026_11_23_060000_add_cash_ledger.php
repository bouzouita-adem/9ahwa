<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('cash_drawers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->restrictOnDelete();
            $table->string('name', 80);
            $table->boolean('is_default')->default(false);
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->unique(['restaurant_id', 'name']);
        });

        Schema::table('table_payments', function (Blueprint $table) {
            $table->foreignId('cash_drawer_id')->nullable()->constrained('cash_drawers')->restrictOnDelete();
        });

        Schema::create('cash_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->restrictOnDelete();
            $table->uuid('request_id');
            $table->string('kind', 16); // deposit, expense, withdrawal, transfer
            $table->foreignId('source_drawer_id')->nullable()->constrained('cash_drawers')->restrictOnDelete();
            $table->foreignId('target_drawer_id')->nullable()->constrained('cash_drawers')->restrictOnDelete();
            $table->unsignedBigInteger('amount_millimes');
            $table->string('category', 32)->nullable();
            $table->string('reason', 255);
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['restaurant_id', 'request_id']);
            $table->index(['restaurant_id', 'created_at']);
        });

        // Existing restaurants and historical cash payments get a default drawer.
        // No financial transaction is created or altered.
        foreach (DB::table('restaurants')->pluck('id') as $restaurantId) {
            $drawerId = DB::table('cash_drawers')->insertGetId([
                'restaurant_id' => $restaurantId, 'name' => 'Caisse principale',
                'is_default' => true, 'active' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('table_payments')->where('restaurant_id', $restaurantId)
                ->where('method', 'cash')->whereNull('cash_drawer_id')
                ->update(['cash_drawer_id' => $drawerId]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('cash_movements');
        Schema::table('table_payments', fn (Blueprint $table) => $table->dropConstrainedForeignId('cash_drawer_id'));
        Schema::dropIfExists('cash_drawers');
    }
};
