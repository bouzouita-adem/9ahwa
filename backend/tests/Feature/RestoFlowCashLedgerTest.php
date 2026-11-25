<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Tests\TestCase;

class RestoFlowCashLedgerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Test migrations run ONLY in isolated in-memory SQLite, never against MySQL.
        config(['database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'database.connections.sqlite.url' => null, 'cache.default' => 'array']);
        DB::purge('sqlite');
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->artisan('migrate', ['--database' => 'sqlite'])->assertSuccessful();
        Artisan::call('db:seed', ['--class' => 'Database\\Seeders\\RestoFlowDemoSeeder', '--force' => true]);
    }

    private function asOwner(string $slug = 'moka'): int
    {
        $restaurant = (int) DB::table('restaurants')->where('slug', $slug)->value('id');
        $owner = User::where('email', $slug.'@restoflow.test')->firstOrFail();
        $this->withToken($owner->createToken('cash-tests', ['business'])->plainTextToken);
        return $restaurant;
    }

    private function body(string $kind, ?int $source, ?int $target, int $amount, ?string $category = null): array
    {
        return ['request_id' => (string) Str::uuid(), 'kind' => $kind,
            'source_drawer_id' => $source, 'target_drawer_id' => $target,
            'amount_millimes' => $amount, 'category' => $category, 'reason' => 'Test cash movement'];
    }

    private function resetApprovalThrottle(): void
    {
        $ownerId = User::where('email', 'moka@restoflow.test')->value('id');
        RateLimiter::clear(md5('financial-approvalsfinancial-approval:'.$ownerId));
    }

    public function test_cash_deposits_expenses_transfers_and_idempotency(): void
    {
        $restaurant = $this->asOwner();
        // Exercise ledger balances independently of the default approval policy;
        // approval enforcement is covered in FinancialApprovalAuditTest.
        DB::table('restaurants')->where('id', $restaurant)
            ->update(['financial_approval_threshold_millimes' => 100000]);
        $drawer = (int) DB::table('cash_drawers')->where('restaurant_id', $restaurant)->value('id');
        $this->postJson('/api/business/cash/drawers', ['name' => 'Terrasse'])
            ->assertCreated();
        $second = (int) DB::table('cash_drawers')->where('restaurant_id', $restaurant)
            ->where('name', 'Terrasse')->value('id');
        $endpoint = '/api/business/cash/movements';
        $deposit = $this->body('deposit', null, $drawer, 25000);
        $this->postJson($endpoint, $deposit)->assertCreated()->assertJsonPath('duplicate', false);
        $this->resetApprovalThrottle();
        $this->postJson($endpoint, $deposit)->assertOk()->assertJsonPath('duplicate', true);
        $this->assertDatabaseCount('cash_movements', 1);
        $altered = $deposit;
        $altered['amount_millimes'] = 26000;
        $this->resetApprovalThrottle();
        $this->postJson($endpoint, $altered)->assertStatus(409);

        $this->resetApprovalThrottle();
        $this->postJson($endpoint, $this->body('expense', $drawer, null, 4000, 'supplies'))
            ->assertCreated();
        $this->resetApprovalThrottle();
        $this->postJson($endpoint, $this->body('transfer', $drawer, $second, 10000))
            ->assertCreated();
        $this->getJson('/api/business/cash/overview')->assertOk()
            ->assertJsonPath('drawers.0.balance_millimes', 11000)
            ->assertJsonPath('drawers.1.balance_millimes', 10000)
            ->assertJsonCount(3, 'movements');
        $this->resetApprovalThrottle();
        $this->postJson($endpoint, $this->body('expense', $drawer, null, 12000, 'supplies'))
            ->assertUnprocessable();
        $this->resetApprovalThrottle();
        $this->postJson($endpoint, $this->body('transfer', $drawer, $drawer, 1000))
            ->assertUnprocessable();
    }

    public function test_permissions_and_restaurant_isolation(): void
    {
        $restaurant = $this->asOwner();
        $roma = (int) DB::table('restaurants')->where('slug', 'roma')->value('id');
        $foreign = (int) DB::table('cash_drawers')->where('restaurant_id', $roma)->value('id');
        $this->postJson('/api/business/cash/movements', $this->body('deposit', null, $foreign, 2000))
            ->assertUnprocessable();
        $this->getJson('/api/business/cash/overview')->assertOk()->assertJsonCount(1, 'drawers');

        $cashier = User::create(['name' => 'Cashier', 'email' => 'cashier@test.test',
            'password' => Hash::make('password123456')]);
        $cashier->role = 'cashier';
        $cashier->restaurant_id = $restaurant;
        $cashier->save();
        
        $this->withToken($cashier->createToken('cash-tests', ['business'])->plainTextToken);
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/user')
        ->assertOk()
        ->assertJsonPath('role', 'cashier');

        $this->getJson('/api/business/cash/overview')->assertOk();
        $this->postJson('/api/business/cash/movements', $this->body('deposit', null,
            (int) DB::table('cash_drawers')->where('restaurant_id', $restaurant)->value('id'), 1000))
            ->assertForbidden();
        $this->postJson('/api/business/cash/drawers', ['name' => 'Non'])
            ->assertForbidden();
    }

    public function test_cash_payments_are_counted_only_in_the_assigned_drawer(): void
    {
        $restaurant = $this->asOwner();
        $this->postJson('/api/business/cash/drawers', ['name' => 'Terrasse'])->assertCreated();
        $default = (int) DB::table('cash_drawers')->where('restaurant_id', $restaurant)
            ->where('is_default', true)->value('id');
        $terrace = (int) DB::table('cash_drawers')->where('restaurant_id', $restaurant)
            ->where('name', 'Terrasse')->value('id');
        $table = DB::table('dining_tables')->where('restaurant_id', $restaurant)->first();
        $visitId = (string) Str::uuid();
        DB::table('dining_tables')->where('id', $table->id)->update([
            'visit_id' => $visitId, 'pin_hash' => Hash::make('987654'),
            'visit_expires_at' => now()->addHours(4),
        ]);
        DB::table('restaurant_orders')->insert([
            'restaurant_id' => $restaurant, 'table_id' => $table->id,
            'visit_id' => $visitId, 'request_id' => (string) Str::uuid(),
            'tracking_hash' => hash('sha256', 'cash-test-order'), 'status' => 'served',
            'total_millimes' => 9000, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $endpoint = '/api/business/operations/tables/'.$table->id.'/payments';
        $body = ['request_id' => (string) Str::uuid(), 'method' => 'cash',
            'amount_millimes' => 4000, 'cash_drawer_id' => $terrace];
        $this->postJson($endpoint, $body)->assertOk()->assertJsonPath('due_millimes', 5000);
        $this->postJson($endpoint, $body)->assertOk()->assertJsonPath('duplicate', true);
        $body['cash_drawer_id'] = $default;
        $this->postJson($endpoint, $body)->assertStatus(409);
        $this->postJson($endpoint, ['request_id' => (string) Str::uuid(),
            'method' => 'card_terminal', 'amount_millimes' => 5000])->assertOk();
        $this->assertDatabaseCount('financial_audit_events', 2);
        $this->assertSame(2, DB::table('financial_audit_events')->where('event_type', 'payment_recorded')->count());
        $this->getJson('/api/business/cash/overview')->assertOk()
            ->assertJsonPath('drawers.0.balance_millimes', 0)
            ->assertJsonPath('drawers.1.balance_millimes', 4000);
    }
}
