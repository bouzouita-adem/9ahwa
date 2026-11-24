<?php

namespace Tests\Feature;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

final class RestoFlowClosingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // In-memory SQLite ONLY: never wipe the user's MySQL database.
        config(['database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'database.connections.sqlite.url' => null, 'cache.default' => 'array']);
        DB::purge('sqlite');
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-24 12:00:00', 'Africa/Tunis'));
        $this->artisan('migrate', ['--database' => 'sqlite'])->assertSuccessful();
        Artisan::call('db:seed', ['--class' => 'Database\\Seeders\\RestoFlowDemoSeeder', '--force' => true]);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function owner(string $slug = 'moka'): int
    {
        $restaurant = (int) DB::table('restaurants')->where('slug', $slug)->value('id');
        $owner = User::where('email', $slug.'@restoflow.test')->firstOrFail();
        $owner->password = Hash::make('valid-password-123');
        $owner->save();
        $this->withToken($owner->createToken('closing-test', ['business'])->plainTextToken);
        $this->app['auth']->forgetGuards();
        return $restaurant;
    }

    private function movement(int $restaurant, int $source, ?int $destination, string $kind, int $amount, string $date): void
    {
        DB::table('cash_movements')->insert([
            'restaurant_id' => $restaurant, 'request_id' => (string) Str::uuid(),
            'kind' => $kind, 'source_drawer_id' => $kind === 'deposit' ? null : $source,
            'target_drawer_id' => $destination, 'amount_millimes' => $amount,
            'category' => $kind === 'expense' ? 'supplies' : null,
            'reason' => 'Test operations', 'recorded_by' => (int) User::where('email', 'moka@restoflow.test')->value('id'),
            'created_at' => $date, 'updated_at' => $date,
        ]);
    }

    public function test_close_after_midnight_and_immutable_snapshot(): void
    {
        $restaurant = $this->owner();
        $default = (int) DB::table('cash_drawers')->where('restaurant_id', $restaurant)->value('id');
        $terrace = DB::table('cash_drawers')->insertGetId([
            'restaurant_id' => $restaurant, 'name' => 'Terrasse', 'active' => true, 'is_default' => false,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        // Tunisian day 2026-11-22 runs from 2026-11-22 03:00 UTC to 2026-11-23 03:00 UTC.
        $this->movement($restaurant, $default, $default, 'deposit', 30000, '2026-11-22 12:00:00');
        $this->movement($restaurant, $default, null, 'expense', 3000, '2026-11-23 01:30:00');
        $this->movement($restaurant, $default, (int) $terrace, 'transfer', 5000, '2026-11-23 02:30:00');
        $table = DB::table('dining_tables')->where('restaurant_id', $restaurant)->first();
        $visit = (string) Str::uuid();
        DB::table('restaurant_orders')->insert([
            'restaurant_id' => $restaurant, 'table_id' => $table->id, 'visit_id' => $visit,
            'request_id' => (string) Str::uuid(), 'tracking_hash' => hash('sha256', $visit),
            'status' => 'served', 'total_millimes' => 12000,
            'created_at' => '2026-11-23 01:00:00', 'updated_at' => '2026-11-23 01:00:00',
        ]);
        DB::table('table_payments')->insert([
            'restaurant_id' => $restaurant, 'table_id' => $table->id,
            'visit_id' => $visit, 'request_id' => (string) Str::uuid(),
            'amount_millimes' => 12000, 'method' => 'cash', 'cash_drawer_id' => $default,
            'recorded_by' => (int) User::where('email', 'moka@restoflow.test')->value('id'),
            'created_at' => '2026-11-23 01:10:00', 'updated_at' => '2026-11-23 01:10:00',
        ]);
        $this->getJson('/api/business/closing/preview?business_date=2026-11-22')
            ->assertOk()->assertJsonPath('status', 'preview')
            ->assertJsonPath('report.window.start_utc', '2026-11-22 03:00:00')
            ->assertJsonPath('report.window.end_utc', '2026-11-23 03:00:00')
            ->assertJsonPath('report.summary.sales_millimes', 12000)
            ->assertJsonPath('report.drawers.0.expected_millimes', 34000)
            ->assertJsonPath('report.drawers.1.expected_millimes', 5000);

        $payload = ['business_date' => '2026-11-22', 'request_id' => (string) Str::uuid(),
            'cash_counts' => [(string) $default => 34000, (string) $terrace => 5000],
            'manager_password' => 'valid-password-123'];
        $this->postJson('/api/business/closing', $payload)->assertCreated()
            ->assertJsonPath('counts.'.$default.'.variance_millimes', 0);
        $this->postJson('/api/business/closing', $payload)->assertOk()
            ->assertJsonPath('duplicate', true);
        $changed = $payload;
        $changed['cash_counts'][(string) $default] = 35000;
        $this->postJson('/api/business/closing', $changed)->assertStatus(409);
        $this->assertDatabaseCount('business_day_closures', 1);
        $this->postJson('/api/business/closing', array_merge($payload, ['request_id' => (string) Str::uuid()]))
            ->assertStatus(409);
        $this->patchJson('/api/business/closing/settings', ['cutoff_time' => '05:00'])->assertStatus(409);
        $id = (int) DB::table('business_day_closures')->value('id');
        $this->getJson('/api/business/closing/history/'.$id)->assertOk()
            ->assertJsonPath('report.summary.sales_millimes', 12000);
        // Later cash operations must not rewrite the historical snapshot.
        $this->movement($restaurant, $default, $default, 'deposit', 9000, '2026-11-23 02:00:00');
        $this->getJson('/api/business/closing/preview?business_date=2026-11-22')->assertOk()
            ->assertJsonPath('status', 'closed')->assertJsonPath('report.drawers.0.expected_millimes', 34000);
    }

    public function test_password_discrepancies_pending_orders_and_tenant_access(): void
    {
        $restaurant = $this->owner();
        $drawer = (int) DB::table('cash_drawers')->where('restaurant_id', $restaurant)->value('id');
        $payload = ['business_date' => '2026-11-22', 'request_id' => (string) Str::uuid(),
            'cash_counts' => [(string) $drawer => 1000], 'manager_password' => 'bad'];
        $this->postJson('/api/business/closing', $payload)->assertForbidden();
        $payload['manager_password'] = 'valid-password-123';
        $this->postJson('/api/business/closing', $payload)->assertStatus(422);
        $payload['discrepancy_reason'] = 'Écart constaté lors du contrôle';
        $this->postJson('/api/business/closing', $payload)->assertCreated();
        $closureId = (int) DB::table('business_day_closures')->value('id');

        // Cross-tenant closure is never visible.
        $this->owner('roma');
        $this->getJson('/api/business/closing/history/'.$closureId)->assertNotFound();

        // Cashier cannot close or read private closing reports.
        $cashier = User::create(['name' => 'Caissier', 'email' => 'closing.cashier@example.test',
            'password' => Hash::make('another-valid-password')]);
        $cashier->role = 'cashier'; $cashier->restaurant_id = $restaurant; $cashier->save();
        $this->withToken($cashier->createToken('closing-test', ['business'])->plainTextToken);
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/business/closing/history')->assertForbidden();
        $this->postJson('/api/business/closing', $payload)->assertForbidden();
    }

    public function test_unfinished_or_unpaid_orders_block_closing(): void
    {
        $restaurant = $this->owner();
        $drawer = (int) DB::table('cash_drawers')->where('restaurant_id', $restaurant)->value('id');
        $table = DB::table('dining_tables')->where('restaurant_id', $restaurant)->first();
        $visit = (string) Str::uuid();
        $orderId = DB::table('restaurant_orders')->insertGetId([
            'restaurant_id' => $restaurant, 'table_id' => $table->id,
            'visit_id' => $visit, 'request_id' => (string) Str::uuid(),
            'tracking_hash' => hash('sha256', $visit), 'status' => 'pending',
            'total_millimes' => 4000, 'created_at' => '2026-11-22 16:00:00',
            'updated_at' => '2026-11-22 16:00:00',
        ]);
        $payload = ['business_date' => '2026-11-22', 'request_id' => (string) Str::uuid(),
            'cash_counts' => [(string) $drawer => 0], 'manager_password' => 'valid-password-123'];
        $this->postJson('/api/business/closing', $payload)->assertStatus(409);
        DB::table('restaurant_orders')->where('id', $orderId)->update(['status' => 'served']);
        $this->postJson('/api/business/closing', $payload)->assertStatus(409); // unpaid
    }
}
