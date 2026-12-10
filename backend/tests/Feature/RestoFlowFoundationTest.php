<?php
namespace Tests\Feature;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;
class RestoFlowFoundationTest extends TestCase {
    protected function setUp():void {
        parent::setUp();
        config(['database.default'=>'sqlite','database.connections.sqlite.database'=>':memory:','database.connections.sqlite.url'=>null,'cache.default'=>'array']);
        DB::purge('sqlite');
        $this->assertSame('sqlite',DB::connection()->getDriverName());
        $this->assertSame(':memory:',DB::connection()->getDatabaseName());
        $this->artisan('migrate',['--database'=>'sqlite'])->assertSuccessful();
        Artisan::call('db:seed',['--class'=>'Database\\Seeders\\RestoFlowDemoSeeder','--force'=>true]);
    }
    public function test_roles_and_restaurants_are_isolated():void {
        $owner=User::where('email','moka@restoflow.test')->firstOrFail();
        $other=DB::table('restaurants')->where('slug','roma')->value('id');
        $table=DB::table('dining_tables')->where('restaurant_id',$other)->first();
        $product=DB::table('menu_products')->where('restaurant_id',$other)->first();
        $token=$owner->createToken('test',['business'])->plainTextToken;
        $this->withToken($token)->getJson('/api/admin/restaurants')->assertForbidden();
        $this->postJson('/api/business/tables/'.$table->id.'/open')->assertNotFound();
        $this->patchJson('/api/business/products/'.$product->id,[])->assertNotFound();
        $this->getJson('/api/business/dashboard')->assertOk()->assertJsonPath('restaurant.slug','moka')->assertJsonMissing(['qr_token'=>$table->qr_token]);
    }
    public function test_pin_tenant_pricing_and_idempotency():void {
        $id=DB::table('restaurants')->where('slug','moka')->value('id');
        $t=DB::table('dining_tables')->where('restaurant_id',$id)->first();
        $p=DB::table('menu_products')->where('restaurant_id',$id)->first();
        $other=DB::table('menu_products')->where('restaurant_id','!=',$id)->first();
        $url='/api/menu/'.$t->qr_token.'/orders';
        $body=['pin'=>'123456','request_id'=>(string)Str::uuid(),'tracking_token'=>bin2hex(random_bytes(32)),'items'=>[['product_id'=>$p->id,'quantity'=>2,'price_millimes'=>1]]];
        $this->postJson($url,$body)->assertUnprocessable();
        DB::table('dining_tables')->where('id',$t->id)->update(['visit_id'=>(string)Str::uuid(),'pin_hash'=>Hash::make('123456'),'visit_expires_at'=>now()->addHour()]);
        $bad=$body;$bad['items'][0]['product_id']=$other->id;
        $this->postJson($url,$bad)->assertUnprocessable();
        $this->postJson($url,$body)->assertCreated()->assertJsonPath('total_millimes',2*(int)$p->price_millimes);
        $this->postJson($url,$body)->assertOk();
        $this->assertDatabaseCount('restaurant_orders',1);
        $this->postJson('/api/tracking',['token'=>$body['tracking_token']])->assertOk();
    }

    public function test_owner_can_create_zones_and_assign_non_overlapping_table_positions(): void
    {
        $owner = User::where('email', 'moka@restoflow.test')->firstOrFail();
        $restaurantId = (int) $owner->restaurant_id;
        $token = $owner->createToken('floor-plan-test', ['business'])->plainTextToken;
        $tables = DB::table('dining_tables')->where('restaurant_id', $restaurantId)->orderBy('id')->get();

        $zoneResponse = $this->withToken($token)->postJson('/api/business/floor-zones', [
            'name' => 'Terrasse', 'branch_id' => null, 'color' => '#357a62',
        ])->assertCreated();
        $zoneId = (int) $zoneResponse->json('id');

        $this->withToken($token)->putJson('/api/business/tables/'.$tables[0]->id.'/layout', [
            'zone_id' => $zoneId, 'layout_x' => 1, 'layout_y' => 2,
        ])->assertNoContent();
        $this->withToken($token)->putJson('/api/business/tables/'.$tables[1]->id.'/layout', [
            'zone_id' => $zoneId, 'layout_x' => 1, 'layout_y' => 2,
        ])->assertStatus(409);

        $this->withToken($token)->getJson('/api/business/dashboard')->assertOk()
            ->assertJsonPath('floor_plan_enabled', true)
            ->assertJsonPath('zones.0.name', 'Terrasse');
        $this->assertDatabaseHas('dining_tables', [
            'id' => $tables[0]->id, 'restaurant_id' => $restaurantId,
            'zone_id' => $zoneId, 'layout_x' => 1, 'layout_y' => 2,
        ]);
    }

    public function test_floor_plan_cannot_cross_tenants_or_change_during_an_active_session(): void
    {
        $owner = User::where('email', 'moka@restoflow.test')->firstOrFail();
        $token = $owner->createToken('floor-plan-isolation-test', ['business'])->plainTextToken;
        $mokaTable = DB::table('dining_tables')->where('restaurant_id', $owner->restaurant_id)->orderBy('id')->first();
        $romaTable = DB::table('dining_tables')->where('restaurant_id', '!=', $owner->restaurant_id)->first();
        $zoneId = $this->withToken($token)->postJson('/api/business/floor-zones', [
            'name' => 'Salle', 'branch_id' => null, 'color' => '#176b58',
        ])->assertCreated()->json('id');

        $this->withToken($token)->putJson('/api/business/tables/'.$romaTable->id.'/layout', [
            'zone_id' => null, 'layout_x' => null, 'layout_y' => null,
        ])->assertNotFound();

        $this->withToken($token)->putJson('/api/business/tables/'.$mokaTable->id.'/layout', [
            'zone_id' => $zoneId, 'layout_x' => 0, 'layout_y' => 0,
        ])->assertNoContent();
        DB::table('dining_tables')->where('id', $mokaTable->id)->update([
            'visit_id' => (string) Str::uuid(), 'visit_expires_at' => now()->addHour(),
        ]);
        $this->withToken($token)->putJson('/api/business/tables/'.$mokaTable->id.'/layout', [
            'zone_id' => $zoneId, 'layout_x' => 1, 'layout_y' => 0,
        ])->assertStatus(409);
        $this->withToken($token)->deleteJson('/api/business/floor-zones/'.$zoneId)->assertStatus(409);
    }

    public function test_floor_zones_are_owner_only_and_match_table_branch_scope(): void
    {
        $owner = User::where('email', 'moka@restoflow.test')->firstOrFail();
        $restaurantId = (int) $owner->restaurant_id;
        $ownerToken = $owner->createToken('floor-plan-branch-test', ['business'])->plainTextToken;
        $waiter = new User();
        $waiter->name = 'Floor Plan Waiter';
        $waiter->email = 'floor-plan-waiter@example.test';
        $waiter->password = Str::random(40);
        $waiter->restaurant_id = $restaurantId;
        $waiter->role = 'waiter';
        $waiter->save();
        $waiterToken = $waiter->createToken('floor-plan-role-test', ['business'])->plainTextToken;

        $this->withToken($waiterToken)->postJson('/api/business/floor-zones', [
            'name' => 'Waiter Zone', 'branch_id' => null, 'color' => '#176b58',
        ])->assertForbidden();

        $branchId = (int) DB::table('restaurant_branches')->insertGetId([
            'restaurant_id' => $restaurantId, 'name' => 'Floor Plan Branch', 'active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $table = DB::table('dining_tables')->where('restaurant_id', $restaurantId)->orderBy('id')->first();
        Auth::forgetGuards();
        $this->withToken($ownerToken)->patchJson('/api/business/tables/'.$table->id.'/branch', [
            'branch_id' => $branchId,
        ])->assertNoContent();
        $globalZoneId = $this->withToken($ownerToken)->postJson('/api/business/floor-zones', [
            'name' => 'Global Zone', 'branch_id' => null, 'color' => '#176b58',
        ])->assertCreated()->json('id');

        $this->withToken($ownerToken)->putJson('/api/business/tables/'.$table->id.'/layout', [
            'zone_id' => $globalZoneId, 'layout_x' => 0, 'layout_y' => 0,
        ])->assertUnprocessable();

        $branchZoneId = $this->withToken($ownerToken)->postJson('/api/business/floor-zones', [
            'name' => 'Branch Zone', 'branch_id' => $branchId, 'color' => '#357a62',
        ])->assertCreated()->json('id');
        $this->withToken($ownerToken)->putJson('/api/business/tables/'.$table->id.'/layout', [
            'zone_id' => $branchZoneId, 'layout_x' => 2, 'layout_y' => 3,
        ])->assertNoContent();
        $this->withToken($ownerToken)->patchJson('/api/business/tables/'.$table->id.'/branch', [
            'branch_id' => null,
        ])->assertNoContent();
        $this->assertDatabaseHas('dining_tables', [
            'id' => $table->id, 'restaurant_id' => $restaurantId,
            'branch_id' => null, 'zone_id' => null, 'layout_x' => null, 'layout_y' => null,
        ]);
    }

    public function test_reservations_are_tenant_scoped_idempotent_and_conflict_checked(): void
    {
        $owner = User::where('email', 'moka@restoflow.test')->firstOrFail();
        $token = $owner->createToken('reservation-test', ['business'])->plainTextToken;
        $tables = DB::table('dining_tables')->where('restaurant_id', $owner->restaurant_id)->orderBy('id')->get();
        $start = now()->addDay()->setTime(18, 0);
        $end = $start->copy()->addHours(2);
        $payload = [
            'table_id' => $tables[0]->id, 'starts_at' => $start->toIso8601String(),
            'ends_at' => $end->toIso8601String(), 'party_size' => 4, 'request_id' => (string) Str::uuid(),
        ];

        $first = $this->withToken($token)->postJson('/api/business/reservations', $payload)->assertCreated();
        $reservationId = (int) $first->json('id');
        $this->withToken($token)->postJson('/api/business/reservations', $payload)
            ->assertOk()->assertJsonPath('id', $reservationId);

        $overlap = $payload;
        $overlap['request_id'] = (string) Str::uuid();
        $overlap['starts_at'] = $start->copy()->addMinutes(30)->toIso8601String();
        $this->withToken($token)->postJson('/api/business/reservations', $overlap)->assertStatus(409);
        $this->withToken($token)->postJson('/api/business/reservations', [
            ...$payload, 'table_id' => DB::table('dining_tables')->where('restaurant_id', '!=', $owner->restaurant_id)->value('id'),
            'request_id' => (string) Str::uuid(),
        ])->assertUnprocessable();

        $this->withToken($token)->postJson('/api/business/reservations/'.$reservationId.'/cancel')->assertNoContent();
        $replacement = $payload;
        $replacement['request_id'] = (string) Str::uuid();
        $this->withToken($token)->postJson('/api/business/reservations', $replacement)->assertCreated();
        $this->assertDatabaseCount('table_reservations', 2);
        $this->assertDatabaseHas('table_reservations', [
            'id' => $reservationId, 'status' => 'cancelled', 'cancelled_by' => $owner->id,
        ]);
    }

    public function test_active_reservations_block_overlapping_table_sessions_and_staff_cannot_manage_them(): void
    {
        $owner = User::where('email', 'moka@restoflow.test')->firstOrFail();
        $restaurantId = (int) $owner->restaurant_id;
        $table = DB::table('dining_tables')->where('restaurant_id', $restaurantId)->orderBy('id')->first();
        $start = now()->addMinutes(10);
        $payload = [
            'table_id' => $table->id, 'starts_at' => $start->toIso8601String(),
            'ends_at' => $start->copy()->addHour()->toIso8601String(),
            'party_size' => 2, 'request_id' => (string) Str::uuid(),
        ];
        $ownerToken = $owner->createToken('reservation-open-table-test', ['business'])->plainTextToken;
        $this->withToken($ownerToken)->postJson('/api/business/reservations', $payload)->assertCreated();

        $waiter = new User();
        $waiter->name = 'Reservation Waiter';
        $waiter->email = 'reservation-waiter@example.test';
        $waiter->password = Str::random(40);
        $waiter->restaurant_id = $restaurantId;
        $waiter->role = 'waiter';
        $waiter->save();
        $waiterToken = $waiter->createToken('reservation-role-test', ['business'])->plainTextToken;
        Auth::forgetGuards();
        $this->withToken($waiterToken)->postJson('/api/business/reservations', $payload)->assertForbidden();

        $this->travelTo($start->copy()->addSeconds(1));
        Auth::forgetGuards();
        $this->withToken($ownerToken)->postJson('/api/business/tables/'.$table->id.'/open')->assertStatus(409);
    }

    public function test_anonymous_feedback_requires_served_order_and_is_idempotent(): void
    {
        $owner = User::where('email', 'moka@restoflow.test')->firstOrFail();
        $restaurantId = (int) $owner->restaurant_id;
        $table = DB::table('dining_tables')->where('restaurant_id', $restaurantId)->firstOrFail();
        $product = DB::table('menu_products')->where('restaurant_id', $restaurantId)->firstOrFail();
        $token = bin2hex(random_bytes(32));
        DB::table('dining_tables')->where('id', $table->id)->update([
            'visit_id' => (string) Str::uuid(), 'pin_hash' => Hash::make('123456'),
            'visit_expires_at' => now()->addHour(),
        ]);

        $order = $this->postJson('/api/menu/'.$table->qr_token.'/orders', [
            'pin' => '123456', 'request_id' => (string) Str::uuid(), 'tracking_token' => $token,
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'option_ids' => []]],
        ])->assertCreated();
        $feedback = ['token' => $token, 'rating' => 5];
        $this->postJson('/api/tracking/feedback', $feedback)->assertStatus(409);

        DB::table('restaurant_orders')->where('id', $order->json('id'))->update(['status' => 'served']);
        $this->postJson('/api/tracking/feedback', $feedback)->assertCreated()
            ->assertJsonPath('submitted', true)->assertJsonPath('rating', 5);
        $this->postJson('/api/tracking/feedback', $feedback)->assertOk()
            ->assertJsonPath('submitted', true)->assertJsonPath('rating', 5);
        $this->postJson('/api/tracking/feedback', ['token' => $token, 'rating' => 4])->assertStatus(409);
        $this->postJson('/api/tracking/feedback', ['token' => $token, 'rating' => 6])->assertUnprocessable();

        $this->assertDatabaseCount('restaurant_order_feedback', 1);
        $this->assertDatabaseHas('restaurant_order_feedback', [
            'restaurant_id' => $restaurantId, 'order_id' => $order->json('id'), 'rating' => 5,
        ]);
        $ownerToken = $owner->createToken('feedback-summary-test', ['business'])->plainTextToken;
        $this->withToken($ownerToken)->getJson('/api/business/feedback')->assertOk()
            ->assertJsonPath('total', 1)->assertJsonPath('distribution.0.rating', 5)
            ->assertJsonPath('distribution.0.count', 1);
        $otherOwner = User::where('email', 'roma@restoflow.test')->firstOrFail();
        $otherToken = $otherOwner->createToken('other-feedback-summary-test', ['business'])->plainTextToken;
        Auth::forgetGuards();
        $this->withToken($otherToken)->getJson('/api/business/feedback')->assertOk()->assertJsonPath('total', 0);
    }
}
