<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Read-only internal accounting preview. Millimes; timestamps stored as UTC. */
final class BusinessDayReport
{
    public const TIMEZONE = 'Africa/Tunis';

    public static function currentDate(string $cutoff): string
    {
        $now = CarbonImmutable::now(self::TIMEZONE);

        return ($now->format('H:i') < $cutoff ? $now->subDay() : $now)->format('Y-m-d');
    }

    public static function lastCompletedDate(string $cutoff): string
    {
        return CarbonImmutable::parse(self::currentDate($cutoff), self::TIMEZONE)->subDay()->format('Y-m-d');
    }

    public static function window(string $businessDate, string $cutoff): array
    {
        [$hour, $minute] = array_map('intval', explode(':', $cutoff));
        $start = CarbonImmutable::createFromFormat('!Y-m-d', $businessDate, self::TIMEZONE)
            ->setTime($hour, $minute);
        $end = $start->addDay();
        return [
            'start_utc' => $start->utc()->format('Y-m-d H:i:s'),
            'end_utc' => $end->utc()->format('Y-m-d H:i:s'),
            'start_local' => $start->format('Y-m-d H:i'),
            'end_local' => $end->format('Y-m-d H:i'),
        ];
    }

    private static function bounded($query, string $start, string $end)
    {
        return $query->where('created_at', '>=', $start)->where('created_at', '<', $end);
    }

    public static function dailyTotals(int $restaurant, string $date, string $cutoff): array
    {
        $window = self::window($date, $cutoff);
        $inWindow = fn (string $table) => self::bounded(
            DB::table($table)->where('restaurant_id', $restaurant), $window['start_utc'], $window['end_utc'],
        );
        $dineIn = $inWindow('restaurant_orders')->where('status', '!=', 'rejected')
            ->selectRaw('COUNT(*) AS order_count, COALESCE(SUM(total_millimes), 0) AS sales')->first();
        $takeaway = $inWindow('takeaway_orders')->where('status', '!=', 'cancelled')
            ->selectRaw('COUNT(*) AS order_count, COALESCE(SUM(total_millimes), 0) AS sales')->first();
        $payments = $inWindow('table_payments')->groupBy('method')->selectRaw('method, SUM(amount_millimes) AS total')
            ->pluck('total', 'method');
        $cash = (int) $payments->get('cash', 0);
        $card = (int) $payments->get('card_terminal', 0);

        return [
            'business_date' => $date,
            'orders_count' => (int) $dineIn->order_count + (int) $takeaway->order_count,
            'sales_millimes' => (int) $dineIn->sales + (int) $takeaway->sales,
            'cash_received_millimes' => $cash,
            'card_terminal_millimes' => $card,
            'other_payments_millimes' => (int) $payments->sum() - $cash - $card,
        ];
    }

    private static function balanceAsOf(int $restaurant, int $drawer, string $before): int
    {
        $cash = (int) DB::table('table_payments')->where('restaurant_id', $restaurant)
            ->where('cash_drawer_id', $drawer)->where('method', 'cash')
            ->where('created_at', '<', $before)->sum('amount_millimes');
        $in = (int) DB::table('cash_movements')->where('restaurant_id', $restaurant)
            ->where('target_drawer_id', $drawer)->where('created_at', '<', $before)
            ->sum('amount_millimes');
        $out = (int) DB::table('cash_movements')->where('restaurant_id', $restaurant)
            ->where('source_drawer_id', $drawer)->where('created_at', '<', $before)
            ->sum('amount_millimes');
        return $cash + $in - $out;
    }

    public static function calculate(int $restaurant, string $date, string $cutoff): array
    {
        $window = self::window($date, $cutoff);
        $start = $window['start_utc'];
        $end = $window['end_utc'];

        $orders = self::bounded(DB::table('restaurant_orders')->where('restaurant_id', $restaurant), $start, $end)
            ->get(['id', 'table_id', 'visit_id', 'status', 'total_millimes']);
        $sold = $orders->where('status', '!=', 'rejected');
        $pendingCount = $orders->whereNotIn('status', ['served', 'rejected'])->count();
        $takeawayOrders = self::bounded(DB::table('takeaway_orders')->where('restaurant_id', $restaurant), $start, $end)
            ->get(['id', 'status', 'total_millimes']);
        $soldTakeaways = $takeawayOrders->where('status', '!=', 'cancelled');
        $pendingTakeawayCount = $takeawayOrders->whereNotIn('status', ['handed_over', 'cancelled'])->count();
        $payments = self::bounded(DB::table('table_payments')->where('restaurant_id', $restaurant), $start, $end)
            ->get(['method', 'cash_drawer_id', 'amount_millimes']);
        $movements = self::bounded(DB::table('cash_movements')->where('restaurant_id', $restaurant), $start, $end)
            ->get(['kind', 'source_drawer_id', 'target_drawer_id', 'amount_millimes']);
        $allDrawers = DB::table('cash_drawers')->where('restaurant_id', $restaurant)
            ->orderByDesc('is_default')->orderBy('id')->get(['id', 'name', 'active']);
        $drawerReport = [];
        foreach ($allDrawers as $drawer) {
            $id = (int) $drawer->id;
            $cash = (int) $payments->where('method', 'cash')->where('cash_drawer_id', $id)
                ->sum('amount_millimes');
            $deposits = (int) $movements->where('kind', 'deposit')->where('target_drawer_id', $id)
                ->sum('amount_millimes');
            $expenses = (int) $movements->where('kind', 'expense')->where('source_drawer_id', $id)
                ->sum('amount_millimes');
            $withdrawals = (int) $movements->where('kind', 'withdrawal')->where('source_drawer_id', $id)
                ->sum('amount_millimes');
            $transfersIn = (int) $movements->where('kind', 'transfer')->where('target_drawer_id', $id)
                ->sum('amount_millimes');
            $transfersOut = (int) $movements->where('kind', 'transfer')->where('source_drawer_id', $id)
                ->sum('amount_millimes');
            $opening = self::balanceAsOf($restaurant, $id, $start);
            $expected = self::balanceAsOf($restaurant, $id, $end);
            $drawerReport[] = [
                'id' => $id, 'name' => $drawer->name, 'active' => (bool) $drawer->active,
                'opening_millimes' => $opening, 'cash_received_millimes' => $cash,
                'deposits_millimes' => $deposits, 'expenses_millimes' => $expenses,
                'withdrawals_millimes' => $withdrawals,
                'transfers_in_millimes' => $transfersIn,
                'transfers_out_millimes' => $transfersOut,
                'expected_millimes' => $expected,
            ];
        }

        // Outstanding charges belonging to visits with an order in this period.
        // Use all orders/payments for those visits up to cutoff to handle visits crossing midnight.
        $unpaidVisits = 0;
        $due = 0;
        $visits = $sold->unique(fn ($o) => $o->table_id.':'.$o->visit_id);
        foreach ($visits as $visit) {
            $visitOrders = (int) DB::table('restaurant_orders')->where('restaurant_id', $restaurant)
                ->where('table_id', $visit->table_id)->where('visit_id', $visit->visit_id)
                ->where('created_at', '<', $end)->where('status', '!=', 'rejected')
                ->sum('total_millimes');
            $visitPaid = (int) DB::table('table_payments')->where('restaurant_id', $restaurant)
                ->where('table_id', $visit->table_id)->where('visit_id', $visit->visit_id)
                ->where('created_at', '<', $end)->sum('amount_millimes');
            if ($visitOrders > $visitPaid) {
                $unpaidVisits++;
                $due += $visitOrders - $visitPaid;
            }
        }
        $unpaidTakeaways = 0;
        foreach ($soldTakeaways as $takeaway) {
            $paid = (int) DB::table('table_payments')->where('restaurant_id', $restaurant)
                ->where('takeaway_order_id', $takeaway->id)->where('created_at', '<', $end)
                ->sum('amount_millimes');
            if ((int) $takeaway->total_millimes > $paid) {
                $unpaidTakeaways++;
                $due += (int) $takeaway->total_millimes - $paid;
            }
        }
        $cashTotal = (int) $payments->where('method', 'cash')->sum('amount_millimes');
        $cardTotal = (int) $payments->where('method', 'card_terminal')->sum('amount_millimes');
        $summary = [
            'orders_count' => $sold->count() + $soldTakeaways->count(),
            'sales_millimes' => (int) $sold->sum('total_millimes') + (int) $soldTakeaways->sum('total_millimes'),
            'cash_received_millimes' => $cashTotal,
            'card_terminal_millimes' => $cardTotal,
            'other_payments_millimes' => (int) $payments->sum('amount_millimes') - $cashTotal - $cardTotal,
            'expenses_millimes' => (int) $movements->where('kind', 'expense')->sum('amount_millimes'),
            'withdrawals_millimes' => (int) $movements->where('kind', 'withdrawal')->sum('amount_millimes'),
            'deposits_millimes' => (int) $movements->where('kind', 'deposit')->sum('amount_millimes'),
            'internal_transfers_millimes' => (int) $movements->where('kind', 'transfer')->sum('amount_millimes'),
            'pending_orders_count' => $pendingCount + $pendingTakeawayCount,
            'unpaid_visits_count' => $unpaidVisits,
            'unpaid_takeaway_orders_count' => $unpaidTakeaways,
            'unpaid_millimes' => $due,
        ];
        $blockers = [];
        if ($pendingCount) $blockers[] = "$pendingCount commande(s) non terminée(s)";
        if ($pendingTakeawayCount) $blockers[] = "$pendingTakeawayCount commande(s) à emporter non terminée(s)";
        if ($unpaidVisits) $blockers[] = "$unpaidVisits addition(s) non réglée(s)";
        if ($unpaidTakeaways) $blockers[] = "$unpaidTakeaways commande(s) à emporter non réglée(s)";
        return [
            'business_date' => $date, 'timezone' => self::TIMEZONE,
            'cutoff_time' => $cutoff, 'window' => $window, 'summary' => $summary,
            'drawers' => $drawerReport, 'blockers' => $blockers,
            'complete' => $date <= self::lastCompletedDate($cutoff),
        ];
    }
}
