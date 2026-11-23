<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::table('users', function (Blueprint $t) {
            $t->boolean('is_active')->default(true);
        });
        Schema::table('menu_products', function (Blueprint $t) {
            $t->string('station', 12)->default('kitchen');
        });
        Schema::table('restaurant_order_items', function (Blueprint $t) {
            $t->string('station', 12)->default('kitchen');
            $t->string('prep_status', 12)->default('pending');
        });
        Schema::create('service_requests', function (Blueprint $t) {
            $t->id();
            $t->foreignId('restaurant_id')->constrained()->restrictOnDelete();
            $t->foreignId('table_id')->constrained('dining_tables')->restrictOnDelete();
            $t->uuid('visit_id');
            $t->string('type', 20);
            $t->string('status', 12)->default('open');
            $t->timestamps();
            $t->index(['restaurant_id', 'status']);
        });
        Schema::create('table_payments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('restaurant_id')->constrained()->restrictOnDelete();
            $t->foreignId('table_id')->constrained('dining_tables')->restrictOnDelete();
            $t->uuid('visit_id');
            $t->uuid('request_id');
            $t->unsignedBigInteger('amount_millimes');
            $t->string('method', 20);
            $t->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $t->timestamps();
            $t->unique(['restaurant_id', 'request_id']);
            $t->index(['restaurant_id', 'table_id', 'visit_id']);
        });
    }
    public function down(): void {
        Schema::dropIfExists('table_payments');
        Schema::dropIfExists('service_requests');
        Schema::table('restaurant_order_items', fn(Blueprint $t) => $t->dropColumn(['station', 'prep_status']));
        Schema::table('menu_products', fn(Blueprint $t) => $t->dropColumn('station'));
        Schema::table('users', fn(Blueprint $t) => $t->dropColumn('is_active'));
    }
};
