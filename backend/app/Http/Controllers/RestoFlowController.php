<?php
namespace App\Http\Controllers;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
class RestoFlowController extends Controller {
    private function tenant(Request $r): int { $u=$r->user(); abort_unless($u->role==='owner' && $u->restaurant_id && $u->tokenCan('business'),403); abort_unless(DB::table('restaurants')->where('id',$u->restaurant_id)->where('active',true)->exists(),403,'Restaurant désactivé'); return (int)$u->restaurant_id; }
    private function admin(Request $r): void {abort_unless($r->user()->role==='super_admin' && $r->user()->tokenCan('admin'),403);}
    public function login(Request $request, string $space)
    {
        $data = $request->validate(['email' => 'required|email|max:255', 'password' => 'required|string|max:255']);
        $user = User::where('email', $data['email'])->first();
        if (!$user || !Hash::check($data['password'], $user->password)) {
            throw ValidationException::withMessages(['email' => 'Identifiants invalides.']);
        }

        return DB::transaction(function () use ($user, $space) {
            // Serialize token issuance with password resets and recheck the verified hash.
            $current = User::query()->lockForUpdate()->find($user->id);
            $roles = $space === 'admin' ? ['super_admin'] : ['owner', 'waiter', 'kitchen', 'bar', 'cashier'];
            if (!$current || $current->password !== $user->password || !$current->is_active || !in_array($current->role, $roles, true)) {
                throw ValidationException::withMessages(['email' => 'Identifiants invalides.']);
            }
            if ($space === 'business') {
                abort_unless(DB::table('restaurants')->where('id', $current->restaurant_id)->where('active', true)->exists(), 403, 'Restaurant désactivé');
            }

            return [
                'token' => $current->createToken('restoflow-'.$space, [$space], now()->addHours(8))->plainTextToken,
                'user' => $current->only(['name', 'email', 'role']),
            ];
        });
    }
    public function logout(Request $r){$r->user()->currentAccessToken()->delete();return response()->noContent();}
    public function user(Request $r){return $r->user()->only(['id','name','email','role','restaurant_id']);}
    public function restaurants(Request $r){$this->admin($r);return DB::table('restaurants')->select('id','name','slug','active','created_at')->orderByDesc('id')->get();}
    public function createRestaurant(Request $r){$this->admin($r);$v=$r->validate(['name'=>'required|string|max:100','slug'=>'required|alpha_dash:ascii|max:80|unique:restaurants,slug','email'=>'required|email|max:255|unique:users,email','password'=>'required|string|min:12|max:128']);return DB::transaction(function()use($v){$id=DB::table('restaurants')->insertGetId(['name'=>$v['name'],'slug'=>$v['slug'],'created_at'=>now(),'updated_at'=>now()]);DB::table('cash_drawers')->insert(['restaurant_id'=>$id,'name'=>'Caisse principale','is_default'=>true,'active'=>true,'created_at'=>now(),'updated_at'=>now()]);DB::table('users')->insert(['name'=>$v['name'],'email'=>$v['email'],'password'=>Hash::make($v['password']),'restaurant_id'=>$id,'role'=>'owner','created_at'=>now(),'updated_at'=>now()]);return response()->json(['id'=>$id],201);});}
    public function updateRestaurant(Request $r,int $id){$this->admin($r);$v=$r->validate(['active'=>'required|boolean']);DB::transaction(function()use($id,$v){abort_unless(DB::table('restaurants')->where('id',$id)->lockForUpdate()->first(),404);DB::table('restaurants')->where('id',$id)->update(['active'=>$v['active'],'updated_at'=>now()]);});return response()->noContent();}
    private function orderList(int $id){$orders=DB::table('restaurant_orders as o')->join('dining_tables as t','t.id','=','o.table_id')->where('o.restaurant_id',$id)->select('o.id','o.status','o.total_millimes','o.created_at','t.name as table_name')->orderByDesc('o.id')->limit(100)->get();$items=DB::table('restaurant_order_items')->whereIn('order_id',$orders->pluck('id'))->select('order_id','name','quantity','unit_millimes')->get()->groupBy('order_id');foreach($orders as $o)$o->items=$items->get($o->id,collect())->values();return $orders;}
    public function dashboard(Request $r){$id=$this->tenant($r);return ['restaurant'=>DB::table('restaurants')->where('id',$id)->first(),'categories'=>DB::table('menu_categories')->where('restaurant_id',$id)->orderBy('name')->get(),'products'=>DB::table('menu_products')->where('restaurant_id',$id)->orderBy('name')->get(),'tables'=>DB::table('dining_tables')->where('restaurant_id',$id)->select('id','name','qr_token','visit_id','visit_expires_at')->orderBy('id')->get(),'orders'=>$this->orderList($id)];}
    public function settings(Request $r){$id=$this->tenant($r);$v=$r->validate(['name'=>'required|string|max:100','color'=>'required|regex:/^#[0-9a-fA-F]{6}$/','auto_accept'=>'required|boolean']);DB::table('restaurants')->where('id',$id)->update($v+['updated_at'=>now()]);return response()->noContent();}
    public function createCategory(Request $r){$id=$this->tenant($r);$v=$r->validate(['name'=>['required','string','max:100',Rule::unique('menu_categories')->where('restaurant_id',$id)]]);return response()->json(['id'=>DB::table('menu_categories')->insertGetId($v+['restaurant_id'=>$id])],201);}
    private function productData(Request $r,int $id):array{return $r->validate(['category_id'=>['required','integer',Rule::exists('menu_categories','id')->where('restaurant_id',$id)],'name'=>'required|string|max:100','description'=>'nullable|string|max:1000','price_millimes'=>'required|integer|min:0|max:10000000','available'=>'required|boolean','station'=>'sometimes|in:kitchen,bar']);}
    public function createProduct(Request $r){$id=$this->tenant($r);$v=$this->productData($r,$id);$v['station']=$v['station']??'kitchen';return response()->json(['id'=>DB::table('menu_products')->insertGetId($v+['restaurant_id'=>$id,'created_at'=>now(),'updated_at'=>now()])],201);}
    public function updateProduct(Request $r,int $id){$tenant=$this->tenant($r);$q=DB::table('menu_products')->where('restaurant_id',$tenant)->where('id',$id);abort_unless($q->exists(),404);$v=$this->productData($r,$tenant);$q->update($v+['updated_at'=>now()]);return response()->noContent();}
    public function createTable(Request $r){$id=$this->tenant($r);$v=$r->validate(['name'=>['required','string','max:60',Rule::unique('dining_tables')->where('restaurant_id',$id)]]);return response()->json(['id'=>DB::table('dining_tables')->insertGetId($v+['restaurant_id'=>$id,'qr_token'=>Str::random(48),'created_at'=>now(),'updated_at'=>now()])],201);}
    private function lockTable(int $tenant,int $id){$t=DB::table('dining_tables')->where('restaurant_id',$tenant)->where('id',$id)->lockForUpdate()->first();abort_unless($t,404);return $t;}
    public function openTable(Request $r,int $id){$tenant=$this->tenant($r);return DB::transaction(function()use($tenant,$id){$t=$this->lockTable($tenant,$id);abort_if($t->visit_id,409,'Fermez d’abord la session existante.');$pin=(string)random_int(100000,999999);$until=now()->addHours(4);DB::table('dining_tables')->where('id',$id)->update(['visit_id'=>(string)Str::uuid(),'pin_hash'=>Hash::make($pin),'visit_expires_at'=>$until,'updated_at'=>now()]);return ['pin'=>$pin,'expires_at'=>$until];});}
    public function closeTable(Request $r,int $id){$tenant=$this->tenant($r);DB::transaction(function()use($tenant,$id){$t=$this->lockTable($tenant,$id);abort_if(DB::table('restaurant_orders')->where('restaurant_id',$tenant)->where('table_id',$id)->where('visit_id',$t->visit_id)->whereNotIn('status',['served','rejected'])->exists(),409,'Commandes en cours.');
        if($t->visit_id){$due=(int)DB::table('restaurant_orders')->where('restaurant_id',$tenant)->where('table_id',$id)->where('visit_id',$t->visit_id)->where('status','!=','rejected')->sum('total_millimes')-(int)DB::table('table_payments')->where('restaurant_id',$tenant)->where('table_id',$id)->where('visit_id',$t->visit_id)->sum('amount_millimes');abort_if($due>0,409,'Addition non réglée.');}
        DB::table('service_requests')->where('restaurant_id',$tenant)->where('table_id',$id)->where('visit_id',$t->visit_id)->where('status','open')->update(['status'=>'resolved','updated_at'=>now()]);
        DB::table('dining_tables')->where('id',$id)->update(['visit_id'=>null,'pin_hash'=>null,'visit_expires_at'=>null,'updated_at'=>now()]);});return response()->noContent();}
    private function tableByToken(string $token,bool $lock=false){$q=DB::table('dining_tables')->where('qr_token',$token);if($lock)$q->lockForUpdate();$t=$q->first();abort_unless($t,404);$q=DB::table('restaurants')->where('id',$t->restaurant_id)->where('active',true);$restaurant=$q->first();abort_unless($restaurant,404);return [$t,$restaurant];}
    private function isOpen($t):bool {return $t->visit_id && $t->visit_expires_at && now()->lt(\Illuminate\Support\Carbon::parse($t->visit_expires_at));}
    public function menu(string $token){[$t,$restaurant]=$this->tableByToken($token);$id=$restaurant->id;return ['restaurant'=>['name'=>$restaurant->name,'color'=>$restaurant->color],'table'=>['name'=>$t->name,'open'=>$this->isOpen($t)],'categories'=>DB::table('menu_categories')->where('restaurant_id',$id)->select('id','name')->get(),'products'=>DB::table('menu_products')->where('restaurant_id',$id)->where('available',true)->select('id','name','category_id','description','price_millimes')->get()];}
    public function placeOrder(Request $r,string $token){$v=$r->validate(['pin'=>'required|string|regex:/^[0-9]{6}$/','request_id'=>'required|uuid','tracking_token'=>'required|string|regex:/^[0-9a-f]{64}$/','items'=>'required|array|min:1|max:30','items.*.product_id'=>'required|integer|distinct','items.*.quantity'=>'required|integer|min:1|max:20']);return DB::transaction(function()use($v,$token){[$t,$restaurant]=$this->tableByToken($token,true);abort_unless($this->isOpen($t) && $t->pin_hash && Hash::check($v['pin'],$t->pin_hash),422,'Session fermée ou PIN incorrect.');$hash=hash('sha256',$v['tracking_token']);$old=DB::table('restaurant_orders')->where('table_id',$t->id)->where('visit_id',$t->visit_id)->where('request_id',$v['request_id'])->first();if($old){abort_unless(hash_equals($old->tracking_hash,$hash),409);return ['id'=>$old->id,'total_millimes'=>$old->total_millimes,'status'=>$old->status];}$products=DB::table('menu_products')->where('restaurant_id',$restaurant->id)->where('available',true)->whereIn('id',array_column($v['items'],'product_id'))->lockForUpdate()->get()->keyBy('id');$items=[];$total=0;foreach($v['items'] as $i){$p=$products->get($i['product_id']);abort_unless($p,422,'Produit indisponible.');$total+=$p->price_millimes*$i['quantity'];$items[]=['product_id'=>$p->id,'name'=>$p->name,'unit_millimes'=>$p->price_millimes,'quantity'=>$i['quantity'],'station'=>$p->station,'prep_status'=>'pending'];}$status=$restaurant->auto_accept?'accepted':'pending';$id=DB::table('restaurant_orders')->insertGetId(['restaurant_id'=>$restaurant->id,'table_id'=>$t->id,'visit_id'=>$t->visit_id,'request_id'=>$v['request_id'],'tracking_hash'=>$hash,'status'=>$status,'total_millimes'=>$total,'created_at'=>now(),'updated_at'=>now()]);foreach($items as $i)DB::table('restaurant_order_items')->insert($i+['order_id'=>$id]);return response()->json(['id'=>$id,'status'=>$status,'total_millimes'=>$total],201);});}
    public function tracking(Request $r){$v=$r->validate(['token'=>'required|string|regex:/^[0-9a-f]{64}$/']);$o=DB::table('restaurant_orders as o')->join('restaurants as r','r.id','=','o.restaurant_id')->where('o.tracking_hash',hash('sha256',$v['token']))->where('r.active',true)->select('o.id','o.status','o.total_millimes')->first();abort_unless($o,404);return $o;}
    public function updateOrder(Request $r,int $id){$tenant=$this->tenant($r);$v=$r->validate(['status'=>'required|in:accepted,rejected,preparing,ready,served']);DB::transaction(function()use($tenant,$id,$v){$q=DB::table('restaurant_orders')->where('restaurant_id',$tenant)->where('id',$id);$o=$q->lockForUpdate()->first();abort_unless($o,404);$next=['pending'=>['accepted','rejected'],'accepted'=>['preparing','rejected'],'preparing'=>['ready'],'ready'=>['served']];abort_unless(in_array($v['status'],$next[$o->status]??[],true),409,'Transition invalide.');$q->update(['status'=>$v['status'],'updated_at'=>now()]);});return response()->noContent();}
}
