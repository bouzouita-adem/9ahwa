<?php

namespace App\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

final class PrintQueue
{
    public const TAKEAWAY_PAYMENT_REQUIRED = 'TAKEAWAY_PAYMENT_REQUIRED';

    public static function enqueueDineIn(int $restaurantId, int $orderId, string $ticketType = 'preparation', ?int $actorId = null, array $change = []): int
    {
        $order = DB::table('restaurant_orders as o')->join('dining_tables as t', 't.id', '=', 'o.table_id')
            ->where('o.restaurant_id', $restaurantId)->where('o.id', $orderId)
            ->first(['o.id', 'o.branch_id', 'o.table_id', 't.name as table_name']);
        if (!$order) return 0;

        $items = DB::table('restaurant_order_items as i')->join('menu_products as p', 'p.id', '=', 'i.product_id')
            ->where('i.order_id', $orderId)->orderBy('i.id')
            ->get(['i.product_id', 'p.category_id', 'i.name', 'i.quantity', 'i.station', 'i.selected_options']);
        $lines = $items->map(fn (object $item): array => [
            'product_id' => (int) $item->product_id, 'category_id' => (int) $item->category_id,
            'name' => $item->name, 'quantity' => (int) $item->quantity, 'station' => $item->station,
            'options' => $item->selected_options ? json_decode($item->selected_options, true, 512, JSON_THROW_ON_ERROR) : [],
        ])->all();

        return self::enqueueLines($restaurantId, $order->branch_id === null ? null : (int) $order->branch_id,
            'dine_in', $orderId, $ticketType, $actorId, 'Table '.$order->table_name, $lines, $change);
    }

    public static function enqueueTakeaway(int $restaurantId, int $orderId, string $ticketType = 'preparation', ?int $actorId = null, array $change = []): int
    {
        $order = DB::table('takeaway_orders')->where('restaurant_id', $restaurantId)->where('id', $orderId)
            ->first(['id', 'branch_id', 'pickup_number', 'total_millimes']);
        if (!$order) return 0;

        if (config('edition.mode') === 'lite' && $ticketType === 'preparation') {
            if (TakeawayPayments::totals($restaurantId, $order)['due_millimes'] > 0
                || self::takeawayJobs($restaurantId, $orderId)->where('ticket_type', 'preparation')->exists()) {
                return 0;
            }
        }

        $items = DB::table('takeaway_order_items as i')->join('menu_products as p', 'p.id', '=', 'i.product_id')
            ->where('i.takeaway_order_id', $orderId)->orderBy('i.id')
            ->get(['i.product_id', 'p.category_id', 'i.name', 'i.quantity', 'i.station', 'i.selected_options']);
        $lines = $items->map(fn (object $item): array => [
            'product_id' => (int) $item->product_id, 'category_id' => (int) $item->category_id,
            'name' => $item->name, 'quantity' => (int) $item->quantity, 'station' => $item->station,
            'options' => $item->selected_options ? json_decode($item->selected_options, true, 512, JSON_THROW_ON_ERROR) : [],
        ])->all();

        return self::enqueueLines($restaurantId, $order->branch_id === null ? null : (int) $order->branch_id,
            'takeaway', $orderId, $ticketType, $actorId, 'Pickup #'.$order->pickup_number, $lines, $change);
    }

    public static function isWaitingForTakeawayPayment(object $job): bool
    {
        if (config('edition.mode') !== 'lite' || $job->source_type !== 'takeaway'
            || !in_array($job->ticket_type, ['preparation', 'modification'], true)) {
            return false;
        }

        $restaurantId = (int) $job->restaurant_id;
        $order = DB::table('takeaway_orders')->where('restaurant_id', $restaurantId)->where('id', $job->source_id)
            ->first(['id', 'total_millimes']);

        return !$order || TakeawayPayments::totals($restaurantId, $order)['due_millimes'] > 0;
    }

    public static function releaseTakeawayPaymentHold(int $restaurantId, int $orderId): int
    {
        // Lock existing tickets, including ones the worker may be putting on hold during this payment.
        $held = self::takeawayJobs($restaurantId, $orderId)->whereIn('ticket_type', ['preparation', 'modification'])
            ->orderBy('id')->lockForUpdate()->get(['id', 'status', 'last_error'])
            ->filter(static fn (object $job): bool => $job->status === 'blocked'
                && $job->last_error === self::TAKEAWAY_PAYMENT_REQUIRED)->pluck('id');

        return DB::table('print_jobs')->whereIn('id', $held)->update([
            'status' => 'queued', 'last_error' => null, 'next_attempt_at' => null, 'updated_at' => now(),
        ]);
    }

    private static function takeawayJobs(int $restaurantId, int $orderId): Builder
    {
        return DB::table('print_jobs')->where('restaurant_id', $restaurantId)->where('source_type', 'takeaway')
            ->where('source_id', $orderId);
    }

    public static function enqueueDineInModification(int $restaurantId, int $orderId, int $actorId, array $changes): int
    {
        $order = DB::table('restaurant_orders as o')->join('dining_tables as t', 't.id', '=', 'o.table_id')
            ->where('o.restaurant_id', $restaurantId)->where('o.id', $orderId)
            ->first(['o.branch_id', 't.name as table_name']);
        if (!$order || $changes === []) return 0;
        [$lines, $safeChanges] = self::modificationLines($changes);
        return self::enqueueLines($restaurantId, $order->branch_id === null ? null : (int) $order->branch_id,
            'dine_in', $orderId, 'modification', $actorId, 'Table '.$order->table_name, $lines, ['items' => $safeChanges]);
    }

    /** Queue a location-change notice for unfinished preparation tickets, when routed printers exist. */
    public static function enqueueTableMovement(int $restaurantId, int $operationId, ?int $branchId,
        int $actorId, string $sourceName, string $destinationName, string $visitId, string $operation): int
    {
        if (!in_array($operation, ['transfer', 'merge'], true)
            || !Schema::hasTable('print_jobs') || !Schema::hasTable('restaurant_printers')) return 0;
        $rows = DB::table('restaurant_orders as orders')
            ->join('restaurant_order_items as item', 'item.order_id', '=', 'orders.id')
            ->join('menu_products as product', 'product.id', '=', 'item.product_id')
            ->where('orders.restaurant_id', $restaurantId)->where('orders.visit_id', $visitId)
            ->whereNotIn('orders.status', ['served', 'rejected'])
            ->orderBy('item.id')->get(['item.product_id', 'product.category_id', 'item.name', 'item.quantity',
                'item.station', 'item.selected_options']);
        if ($rows->isEmpty()) return 0;

        $lines = $rows->map(static fn (object $item): array => [
            'product_id' => (int) $item->product_id,
            'category_id' => (int) $item->category_id,
            'name' => (string) $item->name,
            'quantity' => (int) $item->quantity,
            'station' => (string) $item->station,
            'options' => $item->selected_options
                ? json_decode($item->selected_options, true, 512, JSON_THROW_ON_ERROR) : [],
        ])->all();
        $routed = array_values(array_filter($lines, static fn (array $line): bool =>
            self::printerFor($restaurantId, $branchId, $line) !== null));
        if ($routed === []) return 0;

        return self::enqueueLines($restaurantId, $branchId, 'table_session', $operationId, $operation,
            $actorId, 'Table '.$destinationName, $routed, [
                'movement' => $operation, 'previous_table' => $sourceName, 'destination_table' => $destinationName,
            ]);
    }

    public static function enqueueTakeawayModification(int $restaurantId, int $orderId, int $actorId, array $changes): int
    {
        $order = DB::table('takeaway_orders')->where('restaurant_id', $restaurantId)->where('id', $orderId)
            ->first(['id', 'branch_id', 'pickup_number', 'total_millimes']);
        if (!$order || $changes === []) return 0;
        // The first preparation ticket already includes unpaid edits. If a legacy ticket exists,
        // keep its modification in the queue, where the same payment gate applies to both tickets.
        if (config('edition.mode') === 'lite' && TakeawayPayments::totals($restaurantId, $order)['due_millimes'] > 0
            && !self::takeawayJobs($restaurantId, $orderId)->where('ticket_type', 'preparation')->exists()) {
            return 0;
        }
        [$lines, $safeChanges] = self::modificationLines($changes);
        return self::enqueueLines($restaurantId, $order->branch_id === null ? null : (int) $order->branch_id,
            'takeaway', $orderId, 'modification', $actorId, 'Pickup #'.$order->pickup_number, $lines, ['items' => $safeChanges]);
    }

    /** @return array{0:array<int,array<string,mixed>>,1:array<int,array<string,mixed>>} */
    private static function modificationLines(array $changes): array
    {
        $lines = [];
        $safeChanges = [];
        foreach ($changes as $change) {
            $line = ['product_id' => (int) $change['product_id'], 'category_id' => (int) $change['category_id'],
                'name' => (string) $change['name'], 'quantity' => (int) $change['quantity'],
                'station' => (string) $change['station'], 'options' => $change['options']];
            $lines[] = $line;
            $safeChanges[] = ['name' => $line['name'], 'previous_quantity' => (int) $change['previous_quantity'],
                'quantity' => $line['quantity'], 'station' => $line['station'], 'options' => $line['options']];
        }
        return [$lines, $safeChanges];
    }

    public static function enqueueTest(object $printer, int $actorId): int
    {
        $payload = ['ticket_type' => 'test', 'source_type' => 'test', 'source_id' => null,
            'station' => $printer->station, 'location' => 'Test d’impression',
            'lines' => [['name' => 'SIMULATION TEST', 'quantity' => 1, 'options' => []]]];
        return (int) DB::table('print_jobs')->insertGetId([
            'restaurant_id' => $printer->restaurant_id, 'branch_id' => $printer->branch_id,
            'printer_id' => $printer->id, 'actor_id' => $actorId, 'source_type' => 'test',
            'source_id' => null, 'ticket_type' => 'test', 'station' => $printer->station,
            'operation_key' => hash('sha256', implode('|', ['test', $printer->id, Str::uuid()])),
            'status' => 'queued', 'payload' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'attempt_count' => 0, 'max_attempts' => 5, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public static function enqueuePaymentReceipt(int $restaurantId, int $paymentId, ?int $branchId, int $actorId,
        string $location, int $amountMillimes, string $method): int
    {
        $line = ['product_id' => 0, 'category_id' => 0, 'name' => 'Paiement reçu', 'quantity' => 1,
            'station' => 'receipt', 'options' => []];
        $printer = self::printerFor($restaurantId, $branchId, $line);
        if (!$printer) return 0;
        $operationKey = hash('sha256', implode('|', ['payment-receipt', $restaurantId, $paymentId]));
        if (DB::table('print_jobs')->where('operation_key', $operationKey)->exists()) return 0;
        $payload = ['ticket_type' => 'receipt', 'source_type' => 'payment', 'source_id' => $paymentId,
            'station' => 'receipt', 'location' => $location, 'amount_millimes' => $amountMillimes,
            'payment_method' => $method, 'lines' => [['name' => 'Paiement reçu', 'quantity' => 1, 'options' => []]]];
        DB::table('print_jobs')->insert([
            'restaurant_id' => $restaurantId, 'branch_id' => $branchId, 'printer_id' => (int) $printer->id,
            'actor_id' => $actorId, 'source_type' => 'payment', 'source_id' => $paymentId, 'ticket_type' => 'receipt',
            'station' => 'receipt', 'operation_key' => $operationKey, 'status' => 'queued',
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'attempt_count' => 0, 'max_attempts' => 5, 'created_at' => now(), 'updated_at' => now(),
        ]);
        return 1;
    }

    private static function enqueueLines(int $restaurantId, ?int $branchId, string $sourceType, int $sourceId,
        string $ticketType, ?int $actorId, string $location, array $lines, array $change): int
    {
        if ($lines === []) return 0;
        $revision = $ticketType === 'preparation' ? 1 : (int) DB::table('print_jobs')
            ->where('restaurant_id', $restaurantId)->where('source_type', $sourceType)
            ->where('source_id', $sourceId)->where('ticket_type', $ticketType)->count() + 1;
        $buckets = [];
        foreach ($lines as $line) {
            $printer = self::printerFor($restaurantId, $branchId, $line);
            $key = $line['station'].'|'.($printer ? (int) $printer->id : 'unrouted');
            $buckets[$key] ??= ['station' => $line['station'], 'printer' => $printer, 'lines' => []];
            $buckets[$key]['lines'][] = $line;
        }

        $created = 0;
        foreach ($buckets as $bucket) {
            $payload = ['ticket_type' => $ticketType, 'source_type' => $sourceType, 'source_id' => $sourceId,
                'station' => $bucket['station'], 'location' => $location, 'revision' => $revision,
                'change' => $change, 'lines' => $bucket['lines']];
            $printerId = $bucket['printer'] ? (int) $bucket['printer']->id : null;
            $operationKey = hash('sha256', implode('|', [$restaurantId, $sourceType, $sourceId,
                $ticketType, $revision, $bucket['station'], $printerId ?? 'unrouted']));
            if (DB::table('print_jobs')->where('operation_key', $operationKey)->exists()) continue;
            DB::table('print_jobs')->insert([
                'restaurant_id' => $restaurantId, 'branch_id' => $branchId, 'printer_id' => $printerId,
                'actor_id' => $actorId, 'source_type' => $sourceType, 'source_id' => $sourceId,
                'ticket_type' => $ticketType, 'station' => $bucket['station'], 'operation_key' => $operationKey,
                'status' => $printerId === null ? 'blocked' : 'queued',
                'payload' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'attempt_count' => 0, 'max_attempts' => 5,
                'last_error' => $printerId === null ? 'NO_PRINTER_ROUTE' : null,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $created++;
        }

        return $created;
    }

    private static function printerFor(int $restaurantId, ?int $branchId, array $line): ?object
    {
        if ($branchId !== null && !DB::table('restaurant_branches')->where('restaurant_id', $restaurantId)
            ->where('id', $branchId)->where('active', true)->exists()) return null;
        $scopeKeys = $branchId === null ? ['restaurant'] : ['branch:'.$branchId, 'restaurant'];
        $matchKeys = ['product:'.(int) $line['product_id'], 'category:'.(int) $line['category_id'],
            'station:'.$line['station']];
        $routes = DB::table('printer_routes as route')->join('restaurant_printers as printer', 'printer.id', '=', 'route.printer_id')
            ->whereColumn('printer.restaurant_id', 'route.restaurant_id')
            ->where('route.restaurant_id', $restaurantId)->whereIn('route.scope_key', $scopeKeys)
            ->whereIn('route.match_key', $matchKeys)->where('route.active', true)->where('printer.active', true)
            ->where(function ($query) use ($branchId): void {
                if ($branchId === null) $query->whereNull('route.branch_id');
                else $query->where('route.branch_id', $branchId)->orWhereNull('route.branch_id');
            })
            ->orderByRaw('CASE WHEN route.scope_key = ? THEN 0 ELSE 1 END', ['branch:'.$branchId])
            ->orderByRaw('CASE route.match_key WHEN ? THEN 1 WHEN ? THEN 2 ELSE 3 END', [$matchKeys[0], $matchKeys[1]])
            ->get(['printer.id', 'printer.restaurant_id', 'printer.branch_id', 'printer.station', 'printer.adapter', 'route.station as route_station']);
        foreach ($routes as $printer) {
            if ($printer->station === $line['station'] && $printer->route_station === $line['station']
                && ($printer->branch_id === null || ($branchId !== null && (int) $printer->branch_id === $branchId))) return $printer;
        }

        $query = DB::table('restaurant_printers')->where('restaurant_id', $restaurantId)
            ->where('station', $line['station'])->where('active', true);
        if ($branchId === null) $query->whereNull('branch_id');
        else $query->where(function ($q) use ($branchId): void {
            $q->where('branch_id', $branchId)->orWhereNull('branch_id');
        })->orderByRaw('CASE WHEN branch_id = ? THEN 0 ELSE 1 END', [$branchId]);
        return $query->orderBy('id')->first();
    }
}
