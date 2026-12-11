<?php

namespace Tests\Feature;

use App\Contracts\PrinterAdapter;
use App\Models\User;
use App\Support\PrintQueueProcessor;
use App\Support\Printing\PrinterAddressPolicy;
use App\Support\Printing\EscPosTicketRenderer;
use App\Support\Printing\PrintDeliveryUnknown;
use App\Support\Printing\PrinterTransport;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Support\Carbon;
use Illuminate\Console\Scheduling\Schedule;
use RuntimeException;
use Tests\TestCase;

class Pack07PrintingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
            'database.connections.sqlite.url' => null, 'cache.default' => 'array', 'queue.default' => 'sync']);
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
        return $this->withToken($user->createToken('pack07-test', ['business'])->plainTextToken);
    }

    private function createTakeaway(User $actor, int $productId, ?int $branchId = null): \Illuminate\Testing\TestResponse
    {
        return $this->auth($actor)->postJson('/api/business/takeaway/orders', [
            'request_id' => (string) Str::uuid(), 'branch_id' => $branchId,
            'items' => [['product_id' => $productId, 'quantity' => 2, 'option_ids' => []]],
        ]);
    }

    public function test_printer_configuration_is_owner_only_and_tenant_scoped(): void
    {
        $moka = $this->restaurant('moka');
        $roma = $this->restaurant('roma');
        $mokaOwner = $this->owner($moka);
        $romaOwner = $this->owner($roma);
        $product = DB::table('menu_products')->where('restaurant_id', $moka)->firstOrFail();
        $foreignProduct = DB::table('menu_products')->where('restaurant_id', $roma)->firstOrFail();
        $mokaPrinter = $this->auth($mokaOwner)->postJson('/api/business/printing/printers', [
            'name' => 'Cuisine', 'station' => 'kitchen',
        ])->assertCreated()->json('id');
        $romaPrinter = $this->auth($romaOwner)->postJson('/api/business/printing/printers', [
            'name' => 'Cuisine Roma', 'station' => 'kitchen',
        ])->assertCreated()->json('id');

        $waiter = $this->staff('waiter', $moka);
        $this->auth($waiter)->getJson('/api/business/printing')->assertForbidden();
        $this->auth($mokaOwner)->postJson('/api/business/printing/routes', [
            'selector_type' => 'product', 'selector_id' => $foreignProduct->id,
            'station' => 'kitchen', 'printer_id' => $mokaPrinter,
        ])->assertNotFound();
        $this->postJson('/api/business/printing/routes', [
            'selector_type' => 'product', 'selector_id' => $product->id,
            'station' => 'kitchen', 'printer_id' => $romaPrinter,
        ])->assertUnprocessable();
        $this->getJson('/api/business/printing')->assertJsonMissing(['name' => 'Cuisine Roma']);
    }

    public function test_branch_route_overrides_global_route_and_acceptance_emits_safe_ticket(): void
    {
        $restaurant = $this->restaurant('moka');
        $owner = $this->owner($restaurant);
        $waiter = $this->staff('waiter', $restaurant);
        $product = DB::table('menu_products')->where('restaurant_id', $restaurant)->firstOrFail();
        $category = DB::table('menu_categories')->where('restaurant_id', $restaurant)->firstOrFail();
        $branchId = $this->auth($owner)->postJson('/api/business/printing/branches', ['name' => 'Centre'])->assertCreated()->json('id');
        $this->assertDatabaseHas('printer_audit_events', [
            'restaurant_id' => $restaurant, 'branch_id' => $branchId,
            'actor_id' => $owner->id, 'event_type' => 'branch_created',
        ]);
        $globalPrinter = $this->postJson('/api/business/printing/printers', ['name' => 'Cuisine globale', 'station' => 'kitchen'])->assertCreated()->json('id');
        $branchPrinter = $this->postJson('/api/business/printing/printers', [
            'name' => 'Cuisine Centre', 'station' => 'kitchen', 'branch_id' => $branchId,
        ])->assertCreated()->json('id');
        $this->postJson('/api/business/printing/routes', [
            'selector_type' => 'station', 'station' => 'kitchen', 'printer_id' => $globalPrinter,
        ])->assertCreated();
        $this->postJson('/api/business/printing/routes', [
            'branch_id' => $branchId, 'selector_type' => 'category', 'selector_id' => $category->id,
            'station' => 'kitchen', 'printer_id' => $branchPrinter,
        ])->assertCreated();
        DB::table('restaurants')->where('id', $restaurant)->update(['takeaway_payment_mode' => 'pay_at_pickup']);
        $order = $this->createTakeaway($waiter, (int) $product->id, (int) $branchId)->assertCreated();
        $orderId = (int) $order->json('id');
        $this->auth($waiter)->patchJson('/api/business/takeaway/orders/'.$orderId, ['status' => 'accepted'])->assertNoContent();

        $job = DB::table('print_jobs')->where('restaurant_id', $restaurant)->where('source_type', 'takeaway')
            ->where('source_id', $orderId)->where('ticket_type', 'preparation')->firstOrFail();
        $this->assertSame((int) $branchPrinter, (int) $job->printer_id);
        $this->assertSame('printed', $job->status);
        $payload = json_decode($job->payload, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('Pickup #'.$order->json('pickup_number'), $payload['location']);
        $this->assertArrayNotHasKey('customer_email', $payload);
        $this->assertArrayNotHasKey('customer_phone', $payload);
        $this->assertArrayNotHasKey('tracking_token', $payload);
        $this->assertSame(1, DB::table('print_jobs')->where('operation_key', $job->operation_key)->count());
    }

    public function test_table_session_cannot_open_after_its_branch_is_deactivated(): void
    {
        $restaurant = $this->restaurant('moka');
        $owner = $this->owner($restaurant);
        $branchId = $this->auth($owner)->postJson('/api/business/printing/branches', [
            'name' => 'Inactive branch fixture',
        ])->assertCreated()->json('id');
        $tableId = $this->auth($owner)->postJson('/api/business/tables', [
            'name' => 'Branch table fixture', 'branch_id' => $branchId,
        ])->assertCreated()->json('id');

        // Simulate a pre-existing or concurrently deactivated branch assignment.
        DB::table('restaurant_branches')->where('restaurant_id', $restaurant)
            ->where('id', $branchId)->update(['active' => false]);

        $this->auth($owner)->postJson('/api/business/tables/'.$tableId.'/open')->assertStatus(409);
        $this->assertNull(DB::table('dining_tables')->where('restaurant_id', $restaurant)
            ->where('id', $tableId)->value('visit_id'));
    }

    public function test_missing_printer_route_is_reported_as_blocked_without_losing_order(): void
    {
        $restaurant = $this->restaurant('moka');
        $waiter = $this->staff('waiter', $restaurant);
        $product = DB::table('menu_products')->where('restaurant_id', $restaurant)->firstOrFail();
        DB::table('restaurants')->where('id', $restaurant)->update(['takeaway_payment_mode' => 'pay_at_pickup']);
        $order = $this->createTakeaway($waiter, (int) $product->id)->assertCreated();
        $this->auth($waiter)->patchJson('/api/business/takeaway/orders/'.$order->json('id'), ['status' => 'accepted'])->assertNoContent();
        $job = DB::table('print_jobs')->where('source_type', 'takeaway')->where('source_id', $order->json('id'))->firstOrFail();
        $this->assertSame('blocked', $job->status);
        $this->assertSame('NO_PRINTER_ROUTE', $job->last_error);
        $this->assertSame('accepted', DB::table('takeaway_orders')->where('id', $order->json('id'))->value('status'));
    }

    public function test_dine_in_acceptance_and_waiter_modification_create_separate_routed_tickets(): void
    {
        $restaurant = $this->restaurant('moka');
        $owner = $this->owner($restaurant);
        $waiter = $this->staff('waiter', $restaurant);
        $kitchen = $this->staff('kitchen', $restaurant);
        $table = DB::table('dining_tables')->where('restaurant_id', $restaurant)->firstOrFail();
        $visitId = (string) Str::uuid();
        DB::table('dining_tables')->where('id', $table->id)->update(['visit_id' => $visitId]);
        $product = DB::table('menu_products')->where('restaurant_id', $restaurant)->firstOrFail();
        $printerId = $this->auth($owner)->postJson('/api/business/printing/printers', [
            'name' => 'Cuisine globale', 'station' => 'kitchen',
        ])->assertCreated()->json('id');
        $this->postJson('/api/business/printing/routes', [
            'selector_type' => 'station', 'station' => 'kitchen', 'printer_id' => $printerId,
        ])->assertCreated();
        $orderId = DB::table('restaurant_orders')->insertGetId([
            'restaurant_id' => $restaurant, 'table_id' => $table->id, 'branch_id' => null, 'visit_id' => $visitId,
            'request_id' => (string) Str::uuid(), 'status' => 'pending', 'total_millimes' => (int) $product->price_millimes,
            'tracking_hash' => hash('sha256', Str::random(48)), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $itemId = DB::table('restaurant_order_items')->insertGetId([
            'order_id' => $orderId, 'product_id' => $product->id, 'name' => $product->name,
            'quantity' => 1, 'unit_millimes' => (int) $product->price_millimes, 'station' => 'kitchen', 'prep_status' => 'pending',
            'selected_options' => null,
        ]);

        $this->auth($kitchen)->patchJson('/api/business/operations/orders/'.$orderId, ['status' => 'accepted'])
            ->assertForbidden();
        $this->auth($waiter)->patchJson('/api/business/operations/orders/'.$orderId, ['status' => 'accepted'])
            ->assertNoContent();
        $preparation = DB::table('print_jobs')->where('source_type', 'dine_in')->where('source_id', $orderId)
            ->where('ticket_type', 'preparation')->firstOrFail();
        $this->assertSame((int) $printerId, (int) $preparation->printer_id);
        $this->assertSame((int) $waiter->id, (int) $preparation->actor_id);
        $this->assertSame('printed', $preparation->status);

        $this->auth($waiter)->patchJson('/api/business/operations/orders/'.$orderId.'/items', [
            'items' => [['item_id' => $itemId, 'quantity' => 2]],
        ])->assertNoContent();
        $changeTicket = DB::table('print_jobs')->where('source_type', 'dine_in')->where('source_id', $orderId)
            ->where('ticket_type', 'modification')->firstOrFail();
        $payload = json_decode($changeTicket->payload, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(1, $payload['change']['items'][0]['previous_quantity']);
        $this->assertSame(2, $payload['change']['items'][0]['quantity']);
        $this->assertSame((int) $product->price_millimes * 2,
            (int) DB::table('restaurant_orders')->where('id', $orderId)->value('total_millimes'));
    }

    public function test_quantity_changes_create_modification_tickets_and_paid_orders_are_immutable(): void
    {
        $restaurant = $this->restaurant('moka');
        $owner = $this->owner($restaurant);
        $waiter = $this->staff('waiter', $restaurant);
        $product = DB::table('menu_products')->where('restaurant_id', $restaurant)->firstOrFail();
        DB::table('restaurants')->where('id', $restaurant)->update(['takeaway_payment_mode' => 'pay_at_pickup']);
        $created = $this->createTakeaway($waiter, (int) $product->id)->assertCreated();
        $orderId = (int) $created->json('id');
        $item = DB::table('takeaway_order_items')->where('takeaway_order_id', $orderId)->firstOrFail();
        $this->auth($waiter)->patchJson('/api/business/takeaway/orders/'.$orderId, ['status' => 'accepted'])->assertNoContent();
        $editBody = [
            'items' => [['item_id' => (int) $item->id, 'quantity' => 3]],
        ];
        $this->patchJson('/api/business/takeaway/orders/'.$orderId.'/items', $editBody)->assertNoContent();
        $this->patchJson('/api/business/takeaway/orders/'.$orderId.'/items', $editBody)->assertNoContent();
        $updated = DB::table('takeaway_orders')->where('id', $orderId)->firstOrFail();
        $this->assertSame((int) $product->price_millimes * 3, (int) $updated->total_millimes);
        $modification = DB::table('print_jobs')->where('source_id', $orderId)->where('ticket_type', 'modification')->firstOrFail();
        $payload = json_decode($modification->payload, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(2, $payload['change']['items'][0]['previous_quantity']);
        $this->assertSame(3, $payload['change']['items'][0]['quantity']);
        $this->assertSame(1, DB::table('print_jobs')->where('source_id', $orderId)
            ->where('ticket_type', 'modification')->count());

        $cashier = $this->staff('cashier', $restaurant);
        $this->auth($cashier)->postJson('/api/business/takeaway/orders/'.$orderId.'/payments', [
            'request_id' => (string) Str::uuid(), 'amount_millimes' => (int) $updated->total_millimes, 'method' => 'cash',
        ])->assertOk();
        $this->auth($owner)->patchJson('/api/business/takeaway/orders/'.$orderId.'/items', [
            'items' => [['item_id' => (int) $item->id, 'quantity' => 4]],
        ])->assertStatus(409);
        $this->assertSame(3, (int) DB::table('takeaway_order_items')->where('id', $item->id)->value('quantity'));
    }

    public function test_simulated_printer_errors_are_sanitized_and_retries_are_counted_separately(): void
    {
        $restaurant = $this->restaurant('moka');
        $owner = $this->owner($restaurant);
        $printerId = $this->auth($owner)->postJson('/api/business/printing/printers', [
            'name' => 'Cuisine simulée', 'station' => 'kitchen',
        ])->assertCreated()->json('id');
        app()->instance(PrinterAdapter::class, new class implements PrinterAdapter {
            public function print(object $printer, array $payload, string $operationKey): void
            {
                throw new RuntimeException('sensitive transport detail should never persist');
            }
        });
        $this->postJson('/api/business/printing/printers/'.$printerId.'/test')->assertOk();
        $job = DB::table('print_jobs')->where('printer_id', $printerId)->firstOrFail();
        $this->assertSame('queued', $job->status);
        $this->assertSame('PRINT_ADAPTER_FAILED', $job->last_error);
        $this->assertStringNotContainsString('sensitive transport', $job->last_error);
        $this->assertSame(1, (int) $job->attempt_count);
        $counts = app(PrintQueueProcessor::class)->processPending(1);
        $this->assertSame(['printed' => 0, 'sent' => 0, 'failed' => 0, 'blocked' => 0, 'retried' => 0,
            'delivery_unknown' => 0], $counts);
    }

    public function test_scheduled_print_queue_processes_retries_after_backoff(): void
    {
        $restaurant = $this->restaurant('moka');
        $owner = $this->owner($restaurant);
        $printerId = $this->auth($owner)->postJson('/api/business/printing/printers', [
            'name' => 'Cuisine retry', 'station' => 'kitchen',
        ])->assertCreated()->json('id');

        $adapter = new class implements PrinterAdapter {
            public int $calls = 0;

            public function print(object $printer, array $payload, string $operationKey): void
            {
                $this->calls++;
                if ($this->calls === 1) {
                    throw new RuntimeException('synthetic transient printer failure');
                }
            }
        };
        app()->instance(PrinterAdapter::class, $adapter);

        $scheduledEvent = collect(app(Schedule::class)->events())->first(static fn ($event): bool =>
            str_contains((string) $event->command, 'printing:process-queue'));
        $this->assertNotNull($scheduledEvent, 'Printer retries need a scheduled processor invocation.');
        $this->assertSame('* * * * *', $scheduledEvent->expression);

        $initialTime = Carbon::now();
        Carbon::setTestNow($initialTime);
        try {
            $this->auth($owner)->postJson('/api/business/printing/printers/'.$printerId.'/test')->assertOk();
            $job = DB::table('print_jobs')->where('printer_id', $printerId)->firstOrFail();
            $this->assertSame('queued', $job->status);
            $this->assertSame(1, (int) $job->attempt_count);
            $this->assertNotNull($job->next_attempt_at);

            $this->artisan('printing:process-queue')->assertSuccessful();
            $this->assertSame('queued', DB::table('print_jobs')->where('id', $job->id)->value('status'));

            Carbon::setTestNow($initialTime->copy()->addSeconds(6));
            $this->artisan('printing:process-queue')->assertSuccessful();

            DB::table('print_jobs')->where('id', $job->id)->update([
                'status' => 'printing', 'processing_at' => now()->subMinutes(3),
                'attempt_count' => 2, 'updated_at' => now(),
            ]);
            $this->artisan('printing:process-queue')->assertSuccessful();
        } finally {
            Carbon::setTestNow();
        }

        $completed = DB::table('print_jobs')->where('id', $job->id)->firstOrFail();
        $this->assertSame('printed', $completed->status);
        $this->assertSame(3, (int) $completed->attempt_count);
        $this->assertSame(3, $adapter->calls);
    }

    public function test_stale_print_claim_at_attempt_limit_is_reported_as_failed(): void
    {
        $restaurant = $this->restaurant('moka');
        $jobId = (int) DB::table('print_jobs')->insertGetId([
            'restaurant_id' => $restaurant,
            'branch_id' => null,
            'printer_id' => null,
            'actor_id' => null,
            'source_type' => 'system',
            'source_id' => null,
            'ticket_type' => 'test',
            'station' => 'kitchen',
            'operation_key' => (string) Str::uuid(),
            'status' => 'printing',
            'payload' => json_encode(['title' => 'Timed out synthetic ticket', 'lines' => []], JSON_THROW_ON_ERROR),
            'attempt_count' => 3,
            'max_attempts' => 3,
            'processing_at' => now()->subMinutes(3),
            'next_attempt_at' => null,
            'last_error' => null,
            'created_at' => now()->subMinutes(3),
            'updated_at' => now()->subMinutes(3),
        ]);

        $counts = app(PrintQueueProcessor::class)->processPending(1);

        $this->assertSame(['printed' => 0, 'sent' => 0, 'failed' => 1, 'blocked' => 0, 'retried' => 0,
            'delivery_unknown' => 0], $counts);
        $job = DB::table('print_jobs')->where('id', $jobId)->firstOrFail();
        $this->assertSame('failed', $job->status);
        $this->assertSame('PRINT_WORKER_TIMEOUT', $job->last_error);
        $this->assertNull($job->processing_at);
        $this->assertSame(3, (int) $job->attempt_count);
    }

    public function test_optional_receipt_queue_failure_does_not_rollback_payment_or_financial_audit(): void
    {
        $restaurant = $this->restaurant('moka');
        $owner = $this->owner($restaurant);
        $table = DB::table('dining_tables')->where('restaurant_id', $restaurant)->firstOrFail();
        $visitId = (string) Str::uuid();
        DB::table('dining_tables')->where('id', $table->id)->update(['visit_id' => $visitId]);
        DB::table('restaurant_orders')->insert([
            'restaurant_id' => $restaurant, 'table_id' => $table->id, 'visit_id' => $visitId,
            'request_id' => (string) Str::uuid(), 'status' => 'served', 'total_millimes' => 3000,
            'tracking_hash' => hash('sha256', Str::random(48)), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->auth($owner)->postJson('/api/business/printing/printers', [
            'name' => 'Comptoir simulé', 'station' => 'receipt',
        ])->assertCreated();
        DB::unprepared("CREATE TRIGGER fail_receipt_insert BEFORE INSERT ON print_jobs WHEN NEW.ticket_type = 'receipt' BEGIN SELECT RAISE(ABORT, 'simulated queue outage'); END");

        $this->postJson('/api/business/operations/tables/'.$table->id.'/payments', [
            'request_id' => (string) Str::uuid(), 'amount_millimes' => 3000, 'method' => 'cash',
        ])->assertOk()->assertJsonPath('due_millimes', 0);

        $this->assertSame(1, DB::table('table_payments')->where('restaurant_id', $restaurant)->count());
        $this->assertSame(1, DB::table('financial_audit_events')->where('restaurant_id', $restaurant)
            ->where('event_type', 'payment_recorded')->count());
        $this->assertSame(0, DB::table('print_jobs')->where('ticket_type', 'receipt')->count());
    }

    public function test_payment_receipt_is_queued_once_for_an_idempotent_pos_request(): void
    {
        $restaurant = $this->restaurant('moka');
        $owner = $this->owner($restaurant);
        $table = DB::table('dining_tables')->where('restaurant_id', $restaurant)->firstOrFail();
        $visitId = (string) Str::uuid();
        DB::table('dining_tables')->where('id', $table->id)->update(['visit_id' => $visitId]);
        DB::table('restaurant_orders')->insert([
            'restaurant_id' => $restaurant, 'table_id' => $table->id, 'visit_id' => $visitId,
            'request_id' => (string) Str::uuid(), 'status' => 'served', 'total_millimes' => 3000,
            'tracking_hash' => hash('sha256', Str::random(48)), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->auth($owner)->postJson('/api/business/printing/printers', [
            'name' => 'Comptoir simulé', 'station' => 'receipt',
        ])->assertCreated();
        $requestId = (string) Str::uuid();
        $body = ['request_id' => $requestId, 'amount_millimes' => 3000, 'method' => 'card_terminal'];
        $this->postJson('/api/business/operations/tables/'.$table->id.'/payments', $body)
            ->assertOk()->assertJsonPath('duplicate', false);
        $this->postJson('/api/business/operations/tables/'.$table->id.'/payments', $body)
            ->assertOk()->assertJsonPath('duplicate', true);
        $receipt = DB::table('print_jobs')->where('ticket_type', 'receipt')->firstOrFail();
        $this->assertSame('printed', $receipt->status);
        $payload = json_decode($receipt->payload, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(3000, $payload['amount_millimes']);
        $this->assertSame('card_terminal', $payload['payment_method']);
        $this->assertSame('Table '.$table->name, $payload['location']);
        $this->assertArrayNotHasKey('card_number', $payload);
        $this->assertArrayNotHasKey('customer_email', $payload);
        $this->assertSame(1, DB::table('print_jobs')->where('ticket_type', 'receipt')->count());
        $this->assertSame(1, DB::table('table_payments')->where('restaurant_id', $restaurant)->count());
    }

    public function test_network_printer_requires_an_explicit_private_subnet_and_records_safe_audit_events(): void
    {
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        $restaurant = $this->restaurant('moka');
        $owner = $this->owner($restaurant);
        $this->auth($owner)->postJson('/api/business/printing/printers', [
            'name' => 'LAN printer', 'station' => 'kitchen', 'adapter' => 'network_escpos',
            'host' => '192.168.50.25',
        ])->assertUnprocessable();
        config(['printing.network_enabled' => true, 'printing.network_cidrs' => ['192.168.50.0/24']]);

        $this->auth($owner)->postJson('/api/business/printing/printers', [
            'name' => 'LAN printer', 'station' => 'kitchen', 'adapter' => 'network_escpos',
            'host' => '192.168.51.25',
        ])->assertUnprocessable();
        $printerId = $this->auth($owner)->postJson('/api/business/printing/printers', [
            'name' => 'LAN printer', 'station' => 'kitchen', 'adapter' => 'network_escpos',
            'host' => '192.168.50.25',
        ])->assertCreated()->json('id');

        $transport = new class implements PrinterTransport {
            public ?string $address = null;
            public ?int $port = null;
            public ?string $bytes = null;

            public function send(string $address, int $port, string $bytes): void
            {
                $this->address = $address;
                $this->port = $port;
                $this->bytes = $bytes;
            }
        };
        app()->instance(PrinterTransport::class, $transport);
        $this->auth($owner)->postJson('/api/business/printing/printers/'.$printerId.'/test')->assertOk();

        $job = DB::table('print_jobs')->where('printer_id', $printerId)->firstOrFail();
        $this->assertSame('sent', $job->status);
        $this->assertNotNull($job->sent_at);
        $this->assertNull($job->printed_at);
        $this->assertSame('192.168.50.25', $transport->address);
        $this->assertSame(9100, $transport->port);
        $this->assertStringStartsWith("\x1B@\x1Bt\x13", (string) $transport->bytes);
        $this->assertStringContainsString('TEST', (string) $transport->bytes);
        $this->assertStringEndsWith("\x1D\x56\x00", (string) $transport->bytes);
        $audit = DB::table('printer_audit_events')->where('event_type', 'print_sent')->firstOrFail();
        $details = json_decode($audit->details, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('network_escpos', $details['adapter']);
        $this->assertArrayNotHasKey('host', $details);
        $this->assertArrayNotHasKey('payload', $details);
        $this->assertFalse(PrinterAddressPolicy::isAllowed('127.0.0.1', ['127.0.0.0/8']));
        $this->assertFalse(PrinterAddressPolicy::isAllowed('203.0.113.8', ['203.0.113.0/24']));
        $escapedTicket = app(EscPosTicketRenderer::class)->render([
            'ticket_type' => 'test', 'location' => "synthetic\x1B@location",
            'lines' => [['name' => "Dish\x1DV0", 'quantity' => 1, 'options' => []]],
        ], str_repeat('a', 64));
        $ticketText = substr($escapedTicket, 5, -3);
        $this->assertStringNotContainsString("\x1B", $ticketText);
        $this->assertStringNotContainsString("\x1D", $ticketText);
    }

    public function test_uncertain_network_delivery_is_not_retried_without_owner_confirmation(): void
    {
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        $restaurant = $this->restaurant('moka');
        $owner = $this->owner($restaurant);
        config(['printing.network_enabled' => true, 'printing.network_cidrs' => ['192.168.50.0/24']]);
        $printerId = $this->auth($owner)->postJson('/api/business/printing/printers', [
            'name' => 'LAN printer', 'station' => 'kitchen', 'adapter' => 'network_escpos',
            'host' => '192.168.50.25',
        ])->assertCreated()->json('id');
        $transport = new class implements PrinterTransport {
            public int $calls = 0;

            public function send(string $address, int $port, string $bytes): void
            {
                $this->calls++;
                if ($this->calls === 1) {
                    throw new PrintDeliveryUnknown('PRINT_DELIVERY_UNKNOWN');
                }
            }
        };
        app()->instance(PrinterTransport::class, $transport);
        $this->auth($owner)->postJson('/api/business/printing/printers/'.$printerId.'/test')->assertOk();
        $job = DB::table('print_jobs')->where('printer_id', $printerId)->firstOrFail();
        $this->assertSame('delivery_unknown', $job->status);
        $this->assertSame('PRINT_DELIVERY_UNKNOWN', $job->last_error);
        $this->assertSame(1, $transport->calls);
        app(PrintQueueProcessor::class)->processPending(1);
        $this->assertSame(1, $transport->calls);

        $this->auth($owner)->postJson('/api/business/printing/jobs/'.$job->id.'/retry', [
            'printer_id' => $printerId,
        ])->assertConflict();
        $this->auth($owner)->postJson('/api/business/printing/jobs/'.$job->id.'/retry', [
            'printer_id' => $printerId, 'confirmed_not_printed' => true,
        ])->assertNoContent();
        $this->assertSame('sent', DB::table('print_jobs')->where('id', $job->id)->value('status'));
        $this->assertSame(2, $transport->calls);
        $this->assertDatabaseHas('printer_audit_events', [
            'restaurant_id' => $restaurant, 'actor_id' => $owner->id, 'print_job_id' => $job->id,
            'event_type' => 'print_retry_confirmed',
        ]);
    }

    public function test_stale_network_print_claim_becomes_delivery_unknown_instead_of_being_resent(): void
    {
        $restaurant = $this->restaurant('moka');
        $owner = $this->owner($restaurant);
        config(['printing.network_enabled' => true, 'printing.network_cidrs' => ['192.168.50.0/24']]);
        $printerId = $this->auth($owner)->postJson('/api/business/printing/printers', [
            'name' => 'LAN printer', 'station' => 'kitchen', 'adapter' => 'network_escpos',
            'host' => '192.168.50.25',
        ])->assertCreated()->json('id');
        $jobId = (int) DB::table('print_jobs')->insertGetId([
            'restaurant_id' => $restaurant, 'branch_id' => null, 'printer_id' => $printerId,
            'actor_id' => $owner->id, 'source_type' => 'system', 'source_id' => null,
            'ticket_type' => 'test', 'station' => 'kitchen', 'operation_key' => hash('sha256', Str::uuid()),
            'status' => 'printing', 'payload' => json_encode(['ticket_type' => 'test', 'lines' => []], JSON_THROW_ON_ERROR),
            'attempt_count' => 1, 'max_attempts' => 5, 'processing_at' => now()->subMinutes(3),
            'next_attempt_at' => null, 'last_error' => null, 'created_at' => now()->subMinutes(3), 'updated_at' => now(),
        ]);

        $result = app(PrintQueueProcessor::class)->processPending(1);
        $this->assertSame(1, $result['delivery_unknown']);
        $this->assertSame('delivery_unknown', DB::table('print_jobs')->where('id', $jobId)->value('status'));
        $this->assertSame('PRINT_DELIVERY_UNKNOWN', DB::table('print_jobs')->where('id', $jobId)->value('last_error'));
        $this->assertDatabaseHas('printer_audit_events', [
            'restaurant_id' => $restaurant, 'print_job_id' => $jobId, 'event_type' => 'print_delivery_unknown',
        ]);
    }

    public function test_successful_network_write_with_audit_failure_is_not_retried(): void
    {
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        $restaurant = $this->restaurant('moka');
        $owner = $this->owner($restaurant);
        config(['printing.network_enabled' => true, 'printing.network_cidrs' => ['192.168.50.0/24']]);
        $printerId = $this->auth($owner)->postJson('/api/business/printing/printers', [
            'name' => 'LAN printer', 'station' => 'kitchen', 'adapter' => 'network_escpos',
            'host' => '192.168.50.25',
        ])->assertCreated()->json('id');
        $transport = new class implements PrinterTransport {
            public int $calls = 0;

            public function send(string $address, int $port, string $bytes): void
            {
                $this->calls++;
            }
        };
        app()->instance(PrinterTransport::class, $transport);
        DB::unprepared("CREATE TRIGGER fail_print_sent_audit BEFORE INSERT ON printer_audit_events WHEN NEW.event_type = 'print_sent' BEGIN SELECT RAISE(ABORT, 'synthetic audit outage'); END");

        $this->auth($owner)->postJson('/api/business/printing/printers/'.$printerId.'/test')->assertOk();
        $job = DB::table('print_jobs')->where('printer_id', $printerId)->firstOrFail();
        $this->assertSame('delivery_unknown', $job->status);
        $this->assertSame('PRINT_DELIVERY_UNKNOWN', $job->last_error);
        $this->assertSame(1, $transport->calls);
        app(PrintQueueProcessor::class)->processPending(1);
        $this->assertSame(1, $transport->calls);
        $this->assertDatabaseHas('printer_audit_events', [
            'restaurant_id' => $restaurant, 'print_job_id' => $job->id, 'event_type' => 'print_delivery_unknown',
        ]);
    }
}
