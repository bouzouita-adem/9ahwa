<?php
namespace Tests\Feature;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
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
}
