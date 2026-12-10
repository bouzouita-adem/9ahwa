<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\CashLedger;
use App\Support\FinancialAudit;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

final class TableSessionMutationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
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

    private function owner(int $restaurantId): User
    {
        return User::query()->where('restaurant_id', $restaurantId)->where('role', 'owner')->firstOrFail();
    }

    private function token(User $user): string
    {
        Auth::forgetGuards();
        return $user->createToken('table-session-test', ['business'])->plainTextToken;
    }

    private function employee(string $name, string $email, string $role, int $restaurantId): User
    {
        $user = new User();
        $user->name = $name;
        $user->email = $email;
        $user->password = Hash::make(Str::random(32));
        $user->role = $role;
        $user->restaurant_id = $restaurantId;
        $user->is_active = true;
        $user->save();

        return $user;
    }

    /** @return array{0:object,1:string} */
    private function openSession(int $tableId, string $pin): array
    {
        $visitId = (string) Str::uuid();
        DB::table('dining_tables')->where('id', $tableId)->update([
            'visit_id' => $visitId,
            'pin_hash' => Hash::make($pin),
            'visit_expires_at' => now()->addHours(4),
        ]);
        return [DB::table('dining_tables')->where('id', $tableId)->firstOrFail(), $visitId];
    }

    private function order(int $restaurantId, int $tableId, string $visitId, string $status,
        int $total, ?string $requestId = null): int
    {
        $product = DB::table('menu_products')->where('restaurant_id', $restaurantId)->firstOrFail();
        $id = (int) DB::table('restaurant_orders')->insertGetId([
            'restaurant_id' => $restaurantId, 'table_id' => $tableId, 'visit_id' => $visitId,
            'request_id' => $requestId ?? (string) Str::uuid(), 'tracking_hash' => hash('sha256', Str::random(64)),
            'status' => $status, 'total_millimes' => $total, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('restaurant_order_items')->insert([
            'order_id' => $id, 'product_id' => $product->id, 'name' => 'Snapshot item',
            'unit_millimes' => $total, 'quantity' => 1, 'station' => 'kitchen', 'prep_status' => 'queued',
            'selected_options' => json_encode([['id' => 31, 'name' => 'Old option', 'price_delta_millimes' => 500]], JSON_THROW_ON_ERROR),
        ]);
        return $id;
    }

    private function payment(int $restaurantId, int $tableId, string $visitId, int $amount,
        ?string $requestId = null, string $method = 'card_terminal', ?int $cashDrawerId = null): string
    {
        $requestId ??= (string) Str::uuid();
        DB::table('table_payments')->insert([
            'restaurant_id' => $restaurantId, 'table_id' => $tableId, 'visit_id' => $visitId,
            'request_id' => $requestId, 'amount_millimes' => $amount, 'method' => $method,
            'recorded_by' => $this->owner($restaurantId)->id, 'cash_drawer_id' => $cashDrawerId,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        return $requestId;
    }

    public function test_transfer_moves_unfinished_session_atomically_invalidates_old_pin_and_replays_idempotently(): void
    {
        $restaurantId = $this->restaurant('moka');
        $owner = $this->owner($restaurantId);
        $tables = DB::table('dining_tables')->where('restaurant_id', $restaurantId)->orderBy('id')->limit(2)->get();
        $source = $tables[0];
        $destination = $tables[1];
        $zoneId = DB::table('table_zones')->insertGetId([
            'restaurant_id' => $restaurantId, 'branch_id' => null, 'name' => 'Transfer zone',
            'color' => '#176b58', 'sort_order' => 1, 'active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('dining_tables')->where('id', $destination->id)->update(['zone_id' => $zoneId]);
        $product = DB::table('menu_products')->where('restaurant_id', $restaurantId)->firstOrFail();
        $this->withToken($this->token($owner))->patchJson(
            '/api/business/floor-zones/'.$zoneId.'/prices/'.$product->id, ['price_millimes' => 12345]
        )->assertNoContent();

        [$source, $oldVisit] = $this->openSession((int) $source->id, '123456');
        $orderId = $this->order($restaurantId, (int) $source->id, $oldVisit, 'preparing', 12000);
        $drawer = CashLedger::ensureDefaultDrawer($restaurantId);
        $paymentRequestId = $this->payment($restaurantId, (int) $source->id, $oldVisit, 2000,
            method: 'cash', cashDrawerId: (int) $drawer->id);
        $payment = DB::table('table_payments')->where('request_id', $paymentRequestId)->firstOrFail();
        FinancialAudit::record($restaurantId, $owner, 'payment_recorded', 'table_payment', (int) $payment->id,
            requestId: $paymentRequestId, amountMillimes: 2000, details: [
                'method' => 'cash', 'table_id' => (int) $source->id, 'visit_id' => $oldVisit,
                'cash_drawer_id' => (int) $drawer->id,
            ]);
        DB::table('restaurant_printers')->insert([
            'restaurant_id' => $restaurantId, 'branch_id' => null, 'name' => 'Kitchen transfer test',
            'station' => 'kitchen', 'adapter' => 'simulated', 'active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $serviceId = DB::table('service_requests')->insertGetId([
            'restaurant_id' => $restaurantId, 'table_id' => $source->id, 'visit_id' => $oldVisit,
            'type' => 'call_server', 'status' => 'open', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $mutationRequest = (string) Str::uuid();
        $payload = ['destination_table_id' => (int) $destination->id, 'request_id' => $mutationRequest];

        $response = $this->withToken($this->token($owner))->postJson(
            '/api/business/tables/'.$source->id.'/transfer', $payload
        )->assertOk()->assertJsonPath('duplicate', false)->assertJsonPath('source_table_id', (int) $source->id);
        $newPin = (string) $response->json('pin');
        $this->assertMatchesRegularExpression('/^[0-9]{6}$/', $newPin);
        $this->assertNotSame('123456', $newPin);

        $newVisit = DB::table('dining_tables')->where('id', $destination->id)->value('visit_id');
        $this->assertNotSame($oldVisit, $newVisit);
        $this->assertNull(DB::table('dining_tables')->where('id', $source->id)->value('visit_id'));
        $this->assertDatabaseHas('restaurant_orders', ['id' => $orderId, 'table_id' => $destination->id,
            'visit_id' => $newVisit, 'status' => 'preparing', 'total_millimes' => 12000]);
        $this->assertDatabaseHas('restaurant_order_items', ['order_id' => $orderId, 'name' => 'Snapshot item',
            'prep_status' => 'queued']);
        $this->assertDatabaseHas('table_payments', ['request_id' => $paymentRequestId,
            'table_id' => $destination->id, 'visit_id' => $newVisit, 'amount_millimes' => 2000,
            'method' => 'cash', 'cash_drawer_id' => $drawer->id, 'recorded_by' => $owner->id]);
        $this->assertDatabaseHas('service_requests', ['id' => $serviceId, 'table_id' => $destination->id,
            'visit_id' => $newVisit, 'status' => 'open']);

        $retry = $this->withToken($this->token($owner))->postJson(
            '/api/business/tables/'.$source->id.'/transfer', $payload
        )->assertOk()->assertJsonPath('duplicate', true);
        $this->assertSame($newPin, $retry->json('pin'));
        $this->assertDatabaseCount('table_session_operations', 1);
        $this->assertDatabaseCount('financial_audit_events', 2);
        $storedOperation = DB::table('table_session_operations')->where('request_id', $mutationRequest)->firstOrFail();
        $this->assertNotSame($newPin, $storedOperation->encrypted_pin);
        $this->assertSame($newPin, Crypt::decryptString($storedOperation->encrypted_pin));
        $movementAudit = DB::table('financial_audit_events')->where('request_id', $mutationRequest)->firstOrFail();
        $this->assertStringNotContainsString($newPin, $movementAudit->details);
        $this->assertStringNotContainsString($oldVisit, $movementAudit->details);
        $storedPaymentAudit = DB::table('financial_audit_events')->where('event_type', 'payment_recorded')->firstOrFail();
        $storedDetails = json_decode($storedPaymentAudit->details, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame((int) $source->id, (int) $storedDetails['table_id']);
        $this->assertSame($oldVisit, $storedDetails['visit_id']);
        $movementTicket = DB::table('print_jobs')->where('source_type', 'table_session')->firstOrFail();
        $ticketPayload = json_decode($movementTicket->payload, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('transfer', $ticketPayload['ticket_type']);
        $this->assertSame((string) $source->name, $ticketPayload['change']['previous_table']);

        // An acknowledged payment retry through the old table URL remains a no-op.
        $this->withToken($this->token($owner))->postJson('/api/business/operations/tables/'.$source->id.'/payments', [
            'request_id' => $paymentRequestId, 'amount_millimes' => 2000, 'method' => 'cash',
            'cash_drawer_id' => (int) $drawer->id,
        ])->assertOk()->assertJsonPath('duplicate', true)->assertJsonPath('due_millimes', 10000);
        $this->assertDatabaseCount('table_payments', 1);

        $third = DB::table('dining_tables')->where('restaurant_id', $restaurantId)
            ->whereNotIn('id', [$source->id, $destination->id])->firstOrFail();
        DB::table('dining_tables')->where('id', $third->id)->update(['zone_id' => $zoneId]);
        $secondMove = ['destination_table_id' => (int) $third->id, 'request_id' => (string) Str::uuid()];
        $secondResult = $this->withToken($this->token($owner))->postJson(
            '/api/business/tables/'.$destination->id.'/transfer', $secondMove
        )->assertOk()->assertJsonPath('duplicate', false);
        $finalVisit = DB::table('dining_tables')->where('id', $third->id)->value('visit_id');
        $this->assertDatabaseHas('restaurant_orders', ['id' => $orderId, 'table_id' => $third->id,
            'visit_id' => $finalVisit, 'status' => 'preparing', 'total_millimes' => 12000]);
        $this->assertDatabaseHas('table_payments', ['request_id' => $paymentRequestId,
            'table_id' => $third->id, 'visit_id' => $finalVisit, 'amount_millimes' => 2000,
            'method' => 'cash', 'cash_drawer_id' => $drawer->id, 'recorded_by' => $owner->id]);
        $this->withToken($this->token($owner))->postJson('/api/business/operations/tables/'.$source->id.'/payments', [
            'request_id' => $paymentRequestId, 'amount_millimes' => 2000, 'method' => 'cash',
            'cash_drawer_id' => (int) $drawer->id,
        ])->assertOk()->assertJsonPath('duplicate', true)->assertJsonPath('due_millimes', 10000);
        $this->assertDatabaseCount('table_payments', 1);
        $this->assertDatabaseCount('table_session_operations', 2);
        $this->assertDatabaseCount('financial_audit_events', 3);
        $this->assertDatabaseCount('print_jobs', 2);

        $menu = $this->getJson('/api/menu/'.$third->qr_token)->assertOk();
        $effectiveProduct = collect($menu->json('products'))->firstWhere('id', (int) $product->id);
        $this->assertSame(12345, (int) $effectiveProduct['price_millimes']);
        $this->postJson('/api/menu/'.$third->qr_token.'/orders', [
            'pin' => (string) $secondResult->json('pin'), 'request_id' => (string) Str::uuid(), 'tracking_token' => bin2hex(random_bytes(32)),
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ])->assertCreated()->assertJsonPath('total_millimes', 12345);
        $this->assertSame(12000, (int) DB::table('restaurant_orders')->where('id', $orderId)->value('total_millimes'));
        $this->postJson('/api/menu/'.$source->qr_token.'/orders', [
            'pin' => '123456', 'request_id' => (string) Str::uuid(), 'tracking_token' => bin2hex(random_bytes(32)),
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ])->assertUnprocessable();
    }

    public function test_merge_combines_partial_balances_and_preserves_unfinished_work_and_payment_retries(): void
    {
        $restaurantId = $this->restaurant('moka');
        $owner = $this->owner($restaurantId);
        $tables = DB::table('dining_tables')->where('restaurant_id', $restaurantId)->orderBy('id')->limit(2)->get();
        $source = $tables[0];
        $destination = $tables[1];
        [, $sourceVisit] = $this->openSession((int) $source->id, '123456');
        [, $destinationVisit] = $this->openSession((int) $destination->id, '654321');
        $sourceOrder = $this->order($restaurantId, (int) $source->id, $sourceVisit, 'served', 10000);
        $destinationOrder = $this->order($restaurantId, (int) $destination->id, $destinationVisit, 'preparing', 7000);
        $sourceRequestId = (string) Str::uuid();
        $destinationRequestId = (string) Str::uuid();
        $drawer = CashLedger::ensureDefaultDrawer($restaurantId);
        $sourcePayment = $this->payment($restaurantId, (int) $source->id, $sourceVisit, 4000,
            $sourceRequestId, 'cash', (int) $drawer->id);
        $destinationPayment = $this->payment($restaurantId, (int) $destination->id, $destinationVisit, 2000,
            $destinationRequestId);
        foreach ([
            [(int) $source->id, $sourceVisit, $sourceRequestId, 'cash', (int) $drawer->id, 4000],
            [(int) $destination->id, $destinationVisit, $destinationRequestId, 'card_terminal', null, 2000],
        ] as [$tableId, $visitId, $paymentRequestId, $method, $drawerId, $amount]) {
            $payment = DB::table('table_payments')->where('request_id', $paymentRequestId)->firstOrFail();
            FinancialAudit::record($restaurantId, $owner, 'payment_recorded', 'table_payment', (int) $payment->id,
                requestId: $paymentRequestId, amountMillimes: $amount, details: [
                    'method' => $method, 'table_id' => $tableId, 'visit_id' => $visitId,
                    'cash_drawer_id' => $drawerId,
                ]);
        }
        $sourceService = DB::table('service_requests')->insertGetId([
            'restaurant_id' => $restaurantId, 'table_id' => $source->id, 'visit_id' => $sourceVisit,
            'type' => 'call_server', 'status' => 'open', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $destinationService = DB::table('service_requests')->insertGetId([
            'restaurant_id' => $restaurantId, 'table_id' => $destination->id, 'visit_id' => $destinationVisit,
            'type' => 'request_bill', 'status' => 'resolved', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $request = ['destination_table_id' => (int) $destination->id, 'request_id' => (string) Str::uuid()];

        $result = $this->withToken($this->token($owner))->postJson(
            '/api/business/tables/'.$source->id.'/merge', $request
        )->assertOk()->assertJsonPath('duplicate', false);
        $newPin = (string) $result->json('pin');
        $retry = $this->withToken($this->token($owner))->postJson(
            '/api/business/tables/'.$source->id.'/merge', $request
        )->assertOk()->assertJsonPath('duplicate', true);
        $this->assertSame($newPin, $retry->json('pin'));
        $this->assertDatabaseCount('table_session_operations', 1);
        $this->assertSame(1, DB::table('financial_audit_events')
            ->where('event_type', 'table_sessions_merged')->count());
        $mergeAudit = DB::table('financial_audit_events')
            ->where('event_type', 'table_sessions_merged')->firstOrFail();
        $this->assertSame((int) $owner->id, (int) $mergeAudit->actor_id);
        $this->assertSame((int) $destination->id, (int) $mergeAudit->subject_id);
        $mergeDetails = json_decode($mergeAudit->details, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(2, (int) $mergeDetails['affected_orders']);
        $this->assertSame(2, (int) $mergeDetails['affected_payments']);
        $this->assertSame(2, (int) $mergeDetails['affected_service_requests']);
        $this->assertSame(11000, (int) $mergeDetails['outstanding_millimes']);
        $this->assertStringNotContainsString($newPin, $mergeAudit->details);
        $this->assertStringNotContainsString($sourceVisit, $mergeAudit->details);
        $this->assertStringNotContainsString($destinationVisit, $mergeAudit->details);
        $newVisit = DB::table('dining_tables')->where('id', $destination->id)->value('visit_id');
        $this->assertNotSame($sourceVisit, $newVisit);
        $this->assertNotSame($destinationVisit, $newVisit);
        $this->assertNull(DB::table('dining_tables')->where('id', $source->id)->value('visit_id'));
        foreach (['123456', '654321'] as $stalePin) {
            $this->postJson('/api/menu/'.$destination->qr_token.'/service', [
                'pin' => $stalePin, 'type' => 'request_bill',
            ])->assertUnprocessable();
        }
        $this->postJson('/api/menu/'.$destination->qr_token.'/service', [
            'pin' => $newPin, 'type' => 'request_bill',
        ])->assertCreated();
        $this->assertSame(2, DB::table('restaurant_orders')->where('table_id', $destination->id)
            ->where('visit_id', $newVisit)->count());
        $this->assertDatabaseHas('restaurant_orders', ['id' => $sourceOrder, 'status' => 'served', 'total_millimes' => 10000]);
        $this->assertDatabaseHas('restaurant_orders', ['id' => $destinationOrder, 'status' => 'preparing', 'total_millimes' => 7000]);
        $this->assertSame(2, DB::table('restaurant_order_items')->whereIn('order_id', [$sourceOrder, $destinationOrder])
            ->where('prep_status', 'queued')->count());
        $this->assertSame(2, DB::table('table_payments')->where('table_id', $destination->id)
            ->where('visit_id', $newVisit)->count());
        $this->assertSame(6000, (int) DB::table('table_payments')->where('visit_id', $newVisit)->sum('amount_millimes'));
        $this->assertDatabaseHas('table_payments', ['request_id' => $sourcePayment, 'table_id' => $destination->id,
            'visit_id' => $newVisit, 'amount_millimes' => 4000, 'cash_drawer_id' => $drawer->id,
            'recorded_by' => $owner->id]);
        $this->assertDatabaseHas('service_requests', ['id' => $sourceService, 'table_id' => $destination->id,
            'visit_id' => $newVisit, 'type' => 'call_server', 'status' => 'open']);
        $this->assertDatabaseHas('service_requests', ['id' => $destinationService, 'table_id' => $destination->id,
            'visit_id' => $newVisit, 'type' => 'request_bill', 'status' => 'resolved']);
        foreach ([[$sourcePayment, (int) $source->id, $sourceVisit],
            [$destinationPayment, (int) $destination->id, $destinationVisit]] as [$paymentRequestId, $oldTableId, $oldVisitId]) {
            $audit = DB::table('financial_audit_events')->where('request_id', $paymentRequestId)->firstOrFail();
            $details = json_decode($audit->details, true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame($oldTableId, (int) $details['table_id']);
            $this->assertSame($oldVisitId, $details['visit_id']);
        }

        $this->withToken($this->token($owner))->postJson('/api/business/operations/tables/'.$source->id.'/payments', [
            'request_id' => $sourcePayment, 'amount_millimes' => 4000, 'method' => 'cash',
        ])->assertOk()->assertJsonPath('duplicate', true)->assertJsonPath('due_millimes', 11000);
        DB::table('restaurant_orders')->where('id', $destinationOrder)->update(['status' => 'served']);
        $this->withToken($this->token($owner))->postJson('/api/business/operations/tables/'.$destination->id.'/payments', [
            'request_id' => (string) Str::uuid(), 'amount_millimes' => 11000, 'method' => 'cash',
        ])->assertOk()->assertJsonPath('due_millimes', 0);
        $this->assertDatabaseCount('table_payments', 3);
        $this->assertDatabaseHas('table_payments', ['request_id' => $destinationPayment, 'table_id' => $destination->id,
            'visit_id' => $newVisit, 'amount_millimes' => 2000]);
        $this->assertDatabaseHas('financial_audit_events', ['event_type' => 'table_sessions_merged']);
    }

    public function test_transfer_rejects_occupied_destination_without_mutating_either_session(): void
    {
        $restaurantId = $this->restaurant('moka');
        $owner = $this->owner($restaurantId);
        $tables = DB::table('dining_tables')->where('restaurant_id', $restaurantId)->orderBy('id')->limit(2)->get();
        $source = $tables[0];
        $destination = $tables[1];
        [, $sourceVisit] = $this->openSession((int) $source->id, '123456');
        [, $destinationVisit] = $this->openSession((int) $destination->id, '654321');
        $sourceOrder = $this->order($restaurantId, (int) $source->id, $sourceVisit, 'preparing', 4500);
        $destinationOrder = $this->order($restaurantId, (int) $destination->id, $destinationVisit, 'served', 2700);
        $requestId = (string) Str::uuid();

        $this->withToken($this->token($owner))->postJson('/api/business/tables/'.$source->id.'/transfer', [
            'destination_table_id' => (int) $destination->id,
            'request_id' => $requestId,
        ])->assertStatus(409);

        $this->assertSame($sourceVisit, DB::table('dining_tables')->where('id', $source->id)->value('visit_id'));
        $this->assertSame($destinationVisit, DB::table('dining_tables')->where('id', $destination->id)->value('visit_id'));
        $this->assertDatabaseHas('restaurant_orders', ['id' => $sourceOrder, 'table_id' => $source->id,
            'visit_id' => $sourceVisit, 'status' => 'preparing', 'total_millimes' => 4500]);
        $this->assertDatabaseHas('restaurant_orders', ['id' => $destinationOrder, 'table_id' => $destination->id,
            'visit_id' => $destinationVisit, 'status' => 'served', 'total_millimes' => 2700]);
        $this->assertDatabaseCount('table_session_operations', 0);
        $this->assertSame(0, DB::table('financial_audit_events')->where('request_id', $requestId)->count());
    }

    public function test_waiter_can_transfer_but_cashier_kitchen_cross_tenant_and_cross_branch_are_rejected(): void
    {
        $restaurantId = $this->restaurant('moka');
        $owner = $this->owner($restaurantId);
        $tables = DB::table('dining_tables')->where('restaurant_id', $restaurantId)->orderBy('id')->limit(2)->get();
        [$source] = $this->openSession((int) $tables[0]->id, '123456');
        $waiter = $this->employee('Table Waiter', 'table-waiter@example.test', 'waiter', $restaurantId);
        $this->withToken($this->token($waiter))->postJson('/api/business/tables/'.$source->id.'/transfer', [
            'destination_table_id' => (int) $tables[1]->id, 'request_id' => (string) Str::uuid(),
        ])->assertOk();

        $cashier = $this->employee('Table Cashier', 'table-cashier@example.test', 'cashier', $restaurantId);
        $kitchen = $this->employee('Table Kitchen', 'table-kitchen@example.test', 'kitchen', $restaurantId);
        $moved = DB::table('dining_tables')->where('id', $tables[1]->id)->firstOrFail();
        $empty = DB::table('dining_tables')->where('restaurant_id', $restaurantId)
            ->where('id', '!=', $tables[0]->id)->where('id', '!=', $tables[1]->id)->firstOrFail();
        $payload = ['destination_table_id' => (int) $empty->id, 'request_id' => (string) Str::uuid()];
        $this->withToken($this->token($cashier))->postJson('/api/business/tables/'.$moved->id.'/transfer', $payload)
            ->assertForbidden();
        $this->withToken($this->token($kitchen))->postJson('/api/business/tables/'.$moved->id.'/transfer', $payload)
            ->assertForbidden();

        $romaTable = DB::table('dining_tables')->where('restaurant_id', $this->restaurant('roma'))->firstOrFail();
        $this->withToken($this->token($owner))->postJson('/api/business/tables/'.$moved->id.'/transfer', [
            'destination_table_id' => (int) $romaTable->id, 'request_id' => (string) Str::uuid(),
        ])->assertNotFound();

        $branchId = DB::table('restaurant_branches')->insertGetId([
            'restaurant_id' => $restaurantId, 'name' => 'Mutation branch', 'active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('dining_tables')->where('id', $empty->id)->update(['branch_id' => $branchId]);
        $this->withToken($this->token($owner))->postJson('/api/business/tables/'.$moved->id.'/transfer', [
            'destination_table_id' => (int) $empty->id, 'request_id' => (string) Str::uuid(),
        ])->assertStatus(409);
        $this->assertSame($moved->visit_id, DB::table('dining_tables')->where('id', $moved->id)->value('visit_id'));
    }

    public function test_merge_rejects_overpaid_or_duplicate_request_id_conflicts_without_mutating_sessions(): void
    {
        $restaurantId = $this->restaurant('moka');
        $owner = $this->owner($restaurantId);
        $tables = DB::table('dining_tables')->where('restaurant_id', $restaurantId)->orderBy('id')->limit(2)->get();
        [, $sourceVisit] = $this->openSession((int) $tables[0]->id, '123456');
        [, $destinationVisit] = $this->openSession((int) $tables[1]->id, '654321');
        $sharedRequest = (string) Str::uuid();
        $this->order($restaurantId, (int) $tables[0]->id, $sourceVisit, 'served', 1000, $sharedRequest);
        $this->order($restaurantId, (int) $tables[1]->id, $destinationVisit, 'served', 1000, $sharedRequest);

        $this->withToken($this->token($owner))->postJson('/api/business/tables/'.$tables[0]->id.'/merge', [
            'destination_table_id' => (int) $tables[1]->id, 'request_id' => (string) Str::uuid(),
        ])->assertStatus(409);
        $this->assertSame($sourceVisit, DB::table('dining_tables')->where('id', $tables[0]->id)->value('visit_id'));
        $this->assertSame($destinationVisit, DB::table('dining_tables')->where('id', $tables[1]->id)->value('visit_id'));
        $this->assertDatabaseCount('table_session_operations', 0);

        // Separate sessions with an overpayment are rejected without moving either record.
        DB::table('restaurant_orders')->where('request_id', $sharedRequest)->delete();
        DB::table('restaurant_order_items')->whereNotIn('order_id', DB::table('restaurant_orders')->select('id'))->delete();
        $sourceOrder = $this->order($restaurantId, (int) $tables[0]->id, $sourceVisit, 'served', 1000);
        $this->order($restaurantId, (int) $tables[1]->id, $destinationVisit, 'served', 1000);
        $this->payment($restaurantId, (int) $tables[0]->id, $sourceVisit, 2000);
        $this->withToken($this->token($owner))->postJson('/api/business/tables/'.$tables[0]->id.'/merge', [
            'destination_table_id' => (int) $tables[1]->id, 'request_id' => (string) Str::uuid(),
        ])->assertStatus(409);
        $this->assertDatabaseHas('restaurant_orders', ['id' => $sourceOrder, 'table_id' => $tables[0]->id,
            'visit_id' => $sourceVisit]);
        $this->assertSame($destinationVisit, DB::table('dining_tables')->where('id', $tables[1]->id)->value('visit_id'));
    }

    public function test_financial_audit_failure_rolls_back_table_session_mutation(): void
    {
        $restaurantId = $this->restaurant('moka');
        $owner = $this->owner($restaurantId);
        $tables = DB::table('dining_tables')->where('restaurant_id', $restaurantId)->orderBy('id')->limit(2)->get();
        [, $oldVisit] = $this->openSession((int) $tables[0]->id, '123456');
        $requestId = (string) Str::uuid();
        $operationKey = hash('sha256', implode('|', [$restaurantId, 'table_session_transferred', 'table_session', $requestId]));
        DB::table('financial_audit_events')->insert([
            'restaurant_id' => $restaurantId, 'actor_id' => $owner->id, 'event_type' => 'table_session_transferred',
            'subject_type' => 'table_session', 'subject_id' => $tables[1]->id, 'request_id' => $requestId,
            'operation_key' => $operationKey, 'amount_millimes' => null, 'details' => '{}', 'created_at' => now(),
        ]);

        $this->withToken($this->token($owner))->postJson('/api/business/tables/'.$tables[0]->id.'/transfer', [
            'destination_table_id' => (int) $tables[1]->id, 'request_id' => $requestId,
        ])->assertServerError();
        $this->assertSame($oldVisit, DB::table('dining_tables')->where('id', $tables[0]->id)->value('visit_id'));
        $this->assertNull(DB::table('dining_tables')->where('id', $tables[1]->id)->value('visit_id'));
        $this->assertDatabaseCount('table_session_operations', 0);
    }

    public function test_transfer_preserves_expiry_and_excludes_rejected_orders_from_outstanding_balance(): void
    {
        $restaurantId = $this->restaurant('moka');
        $owner = $this->owner($restaurantId);
        $tables = DB::table('dining_tables')->where('restaurant_id', $restaurantId)->orderBy('id')->limit(2)->get();
        [$source, $sourceVisit] = $this->openSession((int) $tables[0]->id, '123456');
        $sourceExpiry = (string) $source->visit_expires_at;
        $rejectedOrder = $this->order($restaurantId, (int) $source->id, $sourceVisit, 'rejected', 55000);
        $servedOrder = $this->order($restaurantId, (int) $source->id, $sourceVisit, 'served', 5000);
        $paymentRequestId = $this->payment($restaurantId, (int) $source->id, $sourceVisit, 2000);
        $requestId = (string) Str::uuid();

        $this->withToken($this->token($owner))->postJson('/api/business/tables/'.$source->id.'/transfer', [
            'destination_table_id' => (int) $tables[1]->id, 'request_id' => $requestId,
        ])->assertOk()->assertJsonPath('duplicate', false);

        $destination = DB::table('dining_tables')->where('id', $tables[1]->id)->firstOrFail();
        $this->assertSame($sourceExpiry, (string) $destination->visit_expires_at);
        $this->assertNull(DB::table('dining_tables')->where('id', $source->id)->value('visit_id'));
        $this->assertDatabaseHas('restaurant_orders', ['id' => $rejectedOrder, 'table_id' => $destination->id,
            'visit_id' => $destination->visit_id, 'status' => 'rejected', 'total_millimes' => 55000]);
        $this->assertDatabaseHas('restaurant_orders', ['id' => $servedOrder, 'table_id' => $destination->id,
            'visit_id' => $destination->visit_id, 'status' => 'served', 'total_millimes' => 5000]);
        $this->assertDatabaseHas('table_payments', ['request_id' => $paymentRequestId,
            'table_id' => $destination->id, 'visit_id' => $destination->visit_id, 'amount_millimes' => 2000]);
        $audit = DB::table('financial_audit_events')->where('request_id', $requestId)->firstOrFail();
        $details = json_decode($audit->details, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(3000, (int) $details['outstanding_millimes']);
    }

    public function test_transfer_rejects_a_reserved_destination_without_changing_either_session(): void
    {
        $restaurantId = $this->restaurant('moka');
        $owner = $this->owner($restaurantId);
        $tables = DB::table('dining_tables')->where('restaurant_id', $restaurantId)->orderBy('id')->limit(2)->get();
        [, $sourceVisit] = $this->openSession((int) $tables[0]->id, '123456');
        DB::table('table_reservations')->insert([
            'restaurant_id' => $restaurantId, 'table_id' => $tables[1]->id,
            'starts_at' => now()->addMinutes(30)->utc()->format('Y-m-d H:i:s'),
            'ends_at' => now()->addHours(2)->utc()->format('Y-m-d H:i:s'),
            'party_size' => 2, 'status' => 'booked', 'request_id' => (string) Str::uuid(),
            'request_fingerprint' => hash('sha256', 'reservation-test'), 'created_by' => $owner->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->withToken($this->token($owner))->postJson('/api/business/tables/'.$tables[0]->id.'/transfer', [
            'destination_table_id' => (int) $tables[1]->id, 'request_id' => (string) Str::uuid(),
        ])->assertStatus(409);

        $this->assertSame($sourceVisit, DB::table('dining_tables')->where('id', $tables[0]->id)->value('visit_id'));
        $this->assertNull(DB::table('dining_tables')->where('id', $tables[1]->id)->value('visit_id'));
        $this->assertDatabaseCount('table_session_operations', 0);
    }
}
