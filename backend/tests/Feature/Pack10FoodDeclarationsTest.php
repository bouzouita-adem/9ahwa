<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class Pack10FoodDeclarationsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
            'database.connections.sqlite.url' => null, 'cache.default' => 'array']);
        DB::purge('sqlite');
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->artisan('migrate', ['--database' => 'sqlite'])->assertSuccessful();
        Artisan::call('db:seed', ['--class' => 'Database\\Seeders\\RestoFlowDemoSeeder', '--force' => true]);
    }

    private function restaurant(string $slug): int
    {
        return (int) DB::table('restaurants')->where('slug', $slug)->value('id');
    }

    private function table(int $restaurantId): object
    {
        $table = DB::table('dining_tables')->where('restaurant_id', $restaurantId)->firstOrFail();
        DB::table('dining_tables')->where('id', $table->id)->update([
            'visit_id' => (string) Str::uuid(), 'pin_hash' => Hash::make('482951'),
            'visit_expires_at' => now()->addHour(),
        ]);

        return DB::table('dining_tables')->where('id', $table->id)->firstOrFail();
    }

    private function declarations(string $food, string $allergens): array
    {
        return [
            'food_information' => ['fr' => $food, 'en' => null, 'ar' => null],
            'allergen_declarations' => ['fr' => $allergens, 'en' => null, 'ar' => null],
        ];
    }

    public function test_owner_declarations_are_tenant_scoped_and_public_menu_marks_missing_locales_as_unknown(): void
    {
        $moka = $this->restaurant('moka');
        $roma = $this->restaurant('roma');
        $product = DB::table('menu_products')->where('restaurant_id', $moka)->firstOrFail();
        $romaProduct = DB::table('menu_products')->where('restaurant_id', $roma)->firstOrFail();
        $owner = User::where('email', 'moka@restoflow.test')->firstOrFail();
        $token = $owner->createToken('food-info-test', ['business'])->plainTextToken;

        $payload = $this->declarations('Saisie vérifiée par le restaurant.', 'Déclaration saisie par le restaurant.');
        $this->withToken($token)->patchJson('/api/business/products/'.$product->id.'/food-info', $payload)->assertNoContent();
        $this->withToken($token)->patchJson('/api/business/products/'.$romaProduct->id.'/food-info', $payload)->assertNotFound();

        $optionId = $this->withToken($token)->postJson('/api/business/products/'.$product->id.'/options', [
            'name' => 'Option déclarée', 'price_delta_millimes' => 250,
        ])->assertCreated()->json('id');
        $this->withToken($token)->patchJson('/api/business/product-options/'.$optionId.'/food-info', $payload)
            ->assertNoContent();

        $table = $this->table($moka);
        $menu = $this->getJson('/api/menu/'.$table->qr_token)->assertOk();
        $listed = collect($menu->json('products'))->firstWhere('id', (int) $product->id);
        $this->assertSame('Saisie vérifiée par le restaurant.', $listed['food_information']['fr']);
        $this->assertNull($listed['food_information']['en']);
        $this->assertSame('Déclaration saisie par le restaurant.', $listed['allergen_declarations']['fr']);
        $listedOption = collect($listed['options'])->firstWhere('id', $optionId);
        $this->assertSame($payload['allergen_declarations'], $listedOption['allergen_declarations']);

        $waiter = User::create(['name' => 'Waiter', 'email' => 'food-waiter@example.test', 'password' => 'password123456']);
        $waiter->role = 'waiter';
        $waiter->restaurant_id = $moka;
        $waiter->save();
        $this->assertSame('waiter', $waiter->fresh()->role);
        $this->actingAs($waiter, 'sanctum')->patchJson('/api/business/products/'.$product->id.'/food-info', $payload)
            ->assertForbidden();
    }

    public function test_declarations_are_validated_and_snapshotted_on_dine_in_order(): void
    {
        $moka = $this->restaurant('moka');
        $product = DB::table('menu_products')->where('restaurant_id', $moka)->firstOrFail();
        $table = $this->table($moka);
        $owner = User::where('email', 'moka@restoflow.test')->firstOrFail();
        $token = $owner->createToken('food-order-test', ['business'])->plainTextToken;
        $payload = $this->declarations('Description vérifiée.', 'Déclaration vérifiée.');
        $this->withToken($token)->patchJson('/api/business/products/'.$product->id.'/food-info', $payload)->assertNoContent();

        $optionId = $this->withToken($token)->postJson('/api/business/products/'.$product->id.'/options', [
            'name' => 'Option sûre', 'price_delta_millimes' => 700,
        ])->assertCreated()->json('id');
        $optionFood = $this->declarations('Option vérifiée.', 'Déclaration option vérifiée.');
        $this->withToken($token)->patchJson('/api/business/product-options/'.$optionId.'/food-info', $optionFood)->assertNoContent();

        $bad = $payload;
        $bad['allergen_declarations']['de'] = 'Unsupported locale';
        $this->withToken($token)->patchJson('/api/business/products/'.$product->id.'/food-info', $bad)
            ->assertUnprocessable();

        $response = $this->postJson('/api/menu/'.$table->qr_token.'/orders', [
            'pin' => '482951', 'request_id' => (string) Str::uuid(),
            'tracking_token' => bin2hex(random_bytes(32)),
            'items' => [['product_id' => (int) $product->id, 'quantity' => 1, 'option_ids' => [$optionId]]],
        ])->assertCreated();

        $stored = DB::table('restaurant_order_items')->where('order_id', $response->json('id'))->firstOrFail();
        $snapshot = json_decode($stored->food_declarations_snapshot, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($payload['allergen_declarations'], $snapshot['product']['allergen_declarations']);
        $this->assertSame($optionFood['allergen_declarations'], $snapshot['options'][0]['allergen_declarations']);

        $changed = $this->declarations('New description.', 'Updated declaration.');
        $this->withToken($token)->patchJson('/api/business/products/'.$product->id.'/food-info', $changed)->assertNoContent();
        $unchanged = json_decode(DB::table('restaurant_order_items')->where('id', $stored->id)
            ->value('food_declarations_snapshot'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($payload['allergen_declarations'], $unchanged['product']['allergen_declarations']);
    }

    public function test_takeaway_order_freezes_product_and_modifier_food_declarations(): void
    {
        $moka = $this->restaurant('moka');
        $product = DB::table('menu_products')->where('restaurant_id', $moka)->firstOrFail();
        $owner = User::where('email', 'moka@restoflow.test')->firstOrFail();
        $token = $owner->createToken('takeaway-food-test', ['business'])->plainTextToken;
        $productFood = $this->declarations('Plat décrit.', 'Allergènes déclarés par Moka.');
        $this->withToken($token)->patchJson('/api/business/products/'.$product->id.'/food-info', $productFood)->assertNoContent();
        $optionId = $this->withToken($token)->postJson('/api/business/products/'.$product->id.'/options', [
            'name' => 'Option du jour', 'price_delta_millimes' => 400,
        ])->assertCreated()->json('id');
        $optionFood = $this->declarations('Option décrite.', 'Allergènes de l’option déclarés.');
        $this->withToken($token)->patchJson('/api/business/product-options/'.$optionId.'/food-info', $optionFood)->assertNoContent();

        $created = $this->withToken($token)->postJson('/api/business/takeaway/orders', [
            'request_id' => (string) Str::uuid(),
            'items' => [['product_id' => (int) $product->id, 'quantity' => 1, 'option_ids' => [$optionId]]],
        ])->assertCreated();

        $stored = DB::table('takeaway_order_items')->where('takeaway_order_id', $created->json('id'))->firstOrFail();
        $snapshot = json_decode($stored->food_declarations_snapshot, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($productFood['allergen_declarations'], $snapshot['product']['allergen_declarations']);
        $this->assertSame($optionFood['allergen_declarations'], $snapshot['options'][0]['allergen_declarations']);
    }

    public function test_existing_pack_06_workflows_degrade_safely_before_food_migration(): void
    {
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        foreach ([
            'menu_products' => ['food_information', 'allergen_declarations'],
            'menu_product_options' => ['food_information', 'allergen_declarations'],
            'restaurant_order_items' => ['food_declarations_snapshot'],
            'takeaway_order_items' => ['food_declarations_snapshot'],
        ] as $tableName => $columns) {
            Schema::table($tableName, static function ($table) use ($columns): void {
                $table->dropColumn($columns);
            });
        }

        $moka = $this->restaurant('moka');
        $table = $this->table($moka);
        $product = DB::table('menu_products')->where('restaurant_id', $moka)->firstOrFail();
        $owner = User::where('email', 'moka@restoflow.test')->firstOrFail();
        $token = $owner->createToken('pre-food-migration-test', ['business'])->plainTextToken;
        $this->withToken($token)->getJson('/api/business/dashboard')->assertOk();
        $this->withToken($token)->patchJson('/api/business/products/'.$product->id.'/food-info',
            $this->declarations('Plat', 'Allergènes'))->assertStatus(503);

        $menu = $this->getJson('/api/menu/'.$table->qr_token)->assertOk();
        $this->assertNull(collect($menu->json('products'))->firstWhere('id', (int) $product->id)['food_information']);
        $order = $this->postJson('/api/menu/'.$table->qr_token.'/orders', [
            'pin' => '482951', 'request_id' => (string) Str::uuid(),
            'tracking_token' => bin2hex(random_bytes(32)),
            'items' => [['product_id' => (int) $product->id, 'quantity' => 1]],
        ])->assertCreated();
        $this->assertDatabaseHas('restaurant_order_items', ['order_id' => $order->json('id')]);

        $this->withToken($token)->postJson('/api/business/takeaway/orders', [
            'request_id' => (string) Str::uuid(),
            'items' => [['product_id' => (int) $product->id, 'quantity' => 1, 'option_ids' => []]],
        ])->assertCreated();
    }
}
