<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class ProductOptionGroupsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'database.connections.sqlite.url' => null,
            'cache.default' => 'array']);
        DB::purge('sqlite');
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->artisan('migrate', ['--database' => 'sqlite'])->assertSuccessful();
        $this->artisan('db:seed', ['--class' => 'Database\\Seeders\\RestoFlowDemoSeeder', '--force' => true])
            ->assertSuccessful();
    }

    private function restaurant(string $slug): int
    {
        return (int) DB::table('restaurants')->where('slug', $slug)->value('id');
    }

    private function owner(int $restaurantId): User
    {
        return User::query()->where('restaurant_id', $restaurantId)->where('role', 'owner')->firstOrFail();
    }

    private function staff(string $role, int $restaurantId): User
    {
        $user = User::create(['name' => $role, 'email' => $role.'-'.Str::random(8).'@example.test',
            'password' => 'synthetic-test-password']);
        $user->role = $role;
        $user->restaurant_id = $restaurantId;
        $user->is_active = true;
        $user->save();

        return $user;
    }

    private function auth(User $user): self
    {
        Auth::forgetGuards();
        return $this->withToken($user->createToken('option-group-test', ['business'])->plainTextToken);
    }

    private function visit(int $restaurantId): object
    {
        $table = DB::table('dining_tables')->where('restaurant_id', $restaurantId)->firstOrFail();
        DB::table('dining_tables')->where('id', $table->id)->update([
            'visit_id' => (string) Str::uuid(), 'pin_hash' => Hash::make('456789'),
            'visit_expires_at' => now()->addHours(4),
        ]);

        return DB::table('dining_tables')->where('id', $table->id)->firstOrFail();
    }

    private function createGroup(User $owner, int $productId, array $overrides = []): int
    {
        $payload = array_replace(['name' => 'Taille', 'selection_mode' => 'multiple', 'min_selections' => 0,
            'max_selections' => 2], $overrides);

        return (int) $this->auth($owner)->postJson('/api/business/products/'.$productId.'/option-groups', $payload)
            ->assertCreated()->json('id');
    }

    private function createOption(User $owner, int $productId, string $name, int $price, ?int $groupId): int
    {
        return (int) $this->auth($owner)->postJson('/api/business/products/'.$productId.'/options', [
            'name' => $name, 'price_delta_millimes' => $price, 'group_id' => $groupId,
        ])->assertCreated()->json('id');
    }

    private function qrOrder(object $table, int $productId, array $optionIds): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/menu/'.$table->qr_token.'/orders', [
            'pin' => '456789', 'request_id' => (string) Str::uuid(),
            'tracking_token' => bin2hex(random_bytes(32)),
            'items' => [['product_id' => $productId, 'quantity' => 1, 'option_ids' => $optionIds]],
        ]);
    }

    public function test_dine_in_requires_group_minimum_applies_maximum_and_snapshots_group_label(): void
    {
        $restaurant = $this->restaurant('moka');
        $owner = $this->owner($restaurant);
        $product = DB::table('menu_products')->where('restaurant_id', $restaurant)->firstOrFail();
        $table = $this->visit($restaurant);
        $groupId = $this->createGroup($owner, (int) $product->id);
        $first = $this->createOption($owner, (int) $product->id, 'Small', 500, $groupId);
        $second = $this->createOption($owner, (int) $product->id, 'Large', 1200, $groupId);
        $third = $this->createOption($owner, (int) $product->id, 'Family', 2000, $groupId);

        $this->auth($owner)->patchJson('/api/business/option-groups/'.$groupId, [
            'name' => 'Portion', 'selection_mode' => 'multiple', 'min_selections' => 1, 'max_selections' => 2,
        ])->assertNoContent();

        $menu = $this->getJson('/api/menu/'.$table->qr_token)->assertOk()->json();
        $menuProduct = collect($menu['products'])->firstWhere('id', (int) $product->id);
        $this->assertSame('Portion', $menuProduct['option_groups'][0]['name']);
        $this->assertSame(3, count($menuProduct['option_groups'][0]['options']));

        $this->qrOrder($table, (int) $product->id, [])->assertUnprocessable();
        $this->assertDatabaseCount('restaurant_orders', 0);

        $order = $this->qrOrder($table, (int) $product->id, [$first])->assertCreated();
        $this->assertSame((int) $product->price_millimes + 500, (int) $order->json('total_millimes'));
        $snapshot = json_decode(DB::table('restaurant_order_items')->where('order_id', $order->json('id'))
            ->value('selected_options'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame([['id' => $first, 'name' => 'Small', 'price_delta_millimes' => 500,
            'group_name' => 'Portion']], $snapshot);

        $this->qrOrder($table, (int) $product->id, [$first, $second, $third])->assertUnprocessable();
        $this->assertDatabaseCount('restaurant_orders', 1);
    }

    public function test_single_select_is_enforced_and_legacy_free_addons_remain_optional(): void
    {
        $restaurant = $this->restaurant('moka');
        $owner = $this->owner($restaurant);
        $product = DB::table('menu_products')->where('restaurant_id', $restaurant)->firstOrFail();
        $table = $this->visit($restaurant);
        $groupId = $this->createGroup($owner, (int) $product->id, [
            'name' => 'Cuisson', 'selection_mode' => 'single', 'min_selections' => 0, 'max_selections' => 1,
        ]);
        $one = $this->createOption($owner, (int) $product->id, 'À point', 0, $groupId);
        $two = $this->createOption($owner, (int) $product->id, 'Bien cuite', 0, $groupId);
        $free = $this->createOption($owner, (int) $product->id, 'Extra sauce', 300, null);

        $this->qrOrder($table, (int) $product->id, [$one, $two])->assertUnprocessable();
        $this->qrOrder($table, (int) $product->id, [$free])->assertCreated();
    }

    public function test_takeaway_uses_same_required_groups_and_role_tenant_rules(): void
    {
        $moka = $this->restaurant('moka');
        $roma = $this->restaurant('roma');
        $owner = $this->owner($moka);
        $product = DB::table('menu_products')->where('restaurant_id', $moka)->firstOrFail();
        $romaProduct = DB::table('menu_products')->where('restaurant_id', $roma)->firstOrFail();
        $this->auth($owner)->postJson('/api/business/products/'.$romaProduct->id.'/option-groups', [
            'name' => 'Foreign', 'selection_mode' => 'single', 'min_selections' => 0, 'max_selections' => 1,
        ])->assertNotFound();
        $groupId = $this->createGroup($owner, (int) $product->id);
        $optionId = $this->createOption($owner, (int) $product->id, 'Grand', 900, $groupId);
        $this->auth($owner)->patchJson('/api/business/option-groups/'.$groupId, [
            'name' => 'Taille', 'selection_mode' => 'single', 'min_selections' => 1, 'max_selections' => 1,
        ])->assertNoContent();

        $body = ['request_id' => (string) Str::uuid(),
            'items' => [['product_id' => (int) $product->id, 'quantity' => 1, 'option_ids' => []]]];
        $this->auth($owner)->postJson('/api/business/takeaway/orders', $body)->assertUnprocessable();
        $body['request_id'] = (string) Str::uuid();
        $body['items'][0]['option_ids'] = [$optionId];
        $created = $this->auth($owner)->postJson('/api/business/takeaway/orders', $body)->assertCreated();
        $this->assertSame((int) $product->price_millimes + 900, (int) $created->json('total_millimes'));

        $snapshot = json_decode(DB::table('takeaway_order_items')->where('takeaway_order_id', $created->json('id'))
            ->value('selected_options'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('Taille', $snapshot[0]['group_name']);
        $romaOwner = $this->owner($roma);
        $this->auth($romaOwner)->getJson('/api/business/takeaway')->assertOk()->assertJsonCount(0, 'orders');
        $this->auth($romaOwner)->patchJson('/api/business/option-groups/'.$groupId, [
            'name' => 'Cross tenant', 'selection_mode' => 'single', 'min_selections' => 1, 'max_selections' => 1,
        ])->assertNotFound();

        $waiter = $this->staff('waiter', $moka);
        $this->auth($waiter)->postJson('/api/business/products/'.$product->id.'/option-groups', [
            'name' => 'Unauthorized', 'selection_mode' => 'single', 'min_selections' => 0, 'max_selections' => 1,
        ])->assertForbidden();
    }

    public function test_owner_cannot_hide_last_required_choice_or_create_unsatisfiable_group(): void
    {
        $restaurant = $this->restaurant('moka');
        $owner = $this->owner($restaurant);
        $product = DB::table('menu_products')->where('restaurant_id', $restaurant)->firstOrFail();
        $groupId = $this->createGroup($owner, (int) $product->id);
        $optionId = $this->createOption($owner, (int) $product->id, 'Required', 0, $groupId);
        $this->auth($owner)->patchJson('/api/business/option-groups/'.$groupId, [
            'name' => 'Required group', 'selection_mode' => 'multiple', 'min_selections' => 1, 'max_selections' => 1,
        ])->assertNoContent();

        $this->auth($owner)->patchJson('/api/business/product-options/'.$optionId, ['available' => false])
            ->assertUnprocessable();
        $this->assertTrue((bool) DB::table('menu_product_options')->where('id', $optionId)->value('available'));
        $this->auth($owner)->patchJson('/api/business/option-groups/'.$groupId, [
            'name' => 'Required group', 'selection_mode' => 'multiple', 'min_selections' => 2, 'max_selections' => 2,
        ])->assertUnprocessable();
        $this->auth($owner)->patchJson('/api/business/option-groups/'.$groupId, [
            'name' => 'Required group', 'selection_mode' => 'single', 'min_selections' => 2, 'max_selections' => 1,
        ])->assertUnprocessable();
    }
}
