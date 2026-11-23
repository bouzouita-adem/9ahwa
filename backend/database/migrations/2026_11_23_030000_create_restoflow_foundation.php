<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::create('restaurants', function(Blueprint $t){$t->id();$t->string('name');$t->string('slug')->unique();$t->string('color',7)->default('#176b58');$t->boolean('active')->default(true);$t->boolean('auto_accept')->default(false);$t->timestamps();});
        Schema::table('users', function(Blueprint $t){$t->foreignId('restaurant_id')->nullable()->constrained('restaurants')->restrictOnDelete();$t->string('role',20)->default('unassigned');});
        Schema::create('menu_categories', function(Blueprint $t){$t->id();$t->foreignId('restaurant_id')->constrained()->restrictOnDelete();$t->string('name');$t->unique(['restaurant_id','name']);});
        Schema::create('menu_products', function(Blueprint $t){$t->id();$t->foreignId('restaurant_id')->constrained()->restrictOnDelete();$t->foreignId('category_id')->constrained('menu_categories')->restrictOnDelete();$t->string('name');$t->text('description')->nullable();$t->unsignedInteger('price_millimes');$t->boolean('available')->default(true);$t->timestamps();});
        Schema::create('dining_tables', function(Blueprint $t){$t->id();$t->foreignId('restaurant_id')->constrained()->restrictOnDelete();$t->string('name');$t->string('qr_token',64)->unique();$t->uuid('visit_id')->nullable();$t->string('pin_hash')->nullable();$t->timestamp('visit_expires_at')->nullable();$t->unique(['restaurant_id','name']);$t->timestamps();});
        Schema::create('restaurant_orders', function(Blueprint $t){$t->id();$t->foreignId('restaurant_id')->constrained()->restrictOnDelete();$t->foreignId('table_id')->constrained('dining_tables')->restrictOnDelete();$t->uuid('visit_id');$t->uuid('request_id');$t->string('status',20);$t->unsignedBigInteger('total_millimes');$t->string('tracking_hash',64)->unique();$t->timestamps();$t->unique(['table_id','visit_id','request_id']);$t->index(['restaurant_id','status']);});
        Schema::create('restaurant_order_items', function(Blueprint $t){$t->id();$t->foreignId('order_id')->constrained('restaurant_orders')->cascadeOnDelete();$t->foreignId('product_id')->constrained('menu_products')->restrictOnDelete();$t->string('name');$t->unsignedInteger('unit_millimes');$t->unsignedSmallInteger('quantity');});
    }
    public function down(): void {Schema::dropIfExists('restaurant_order_items');Schema::dropIfExists('restaurant_orders');Schema::dropIfExists('dining_tables');Schema::dropIfExists('menu_products');Schema::dropIfExists('menu_categories');Schema::table('users',function(Blueprint $t){$t->dropConstrainedForeignId('restaurant_id');$t->dropColumn('role');});Schema::dropIfExists('restaurants');}
};
