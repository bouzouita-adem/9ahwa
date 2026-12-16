<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

final class TakeawayPayments
{
    public const BEFORE_PREPARATION = 'pay_before_preparation';

    public const AT_PICKUP = 'pay_at_pickup';

    public static function modeForNewOrders(string $configuredMode): string
    {
        return config('edition.mode') === 'lite' ? self::BEFORE_PREPARATION : $configuredMode;
    }

    public static function requiresPaymentBeforePreparation(string $orderMode): bool
    {
        return self::modeForNewOrders($orderMode) === self::BEFORE_PREPARATION;
    }

    /** @return array{paid_millimes:int,due_millimes:int} */
    public static function totals(int $restaurantId, object $order, bool $lockPayments = false): array
    {
        $payments = DB::table('table_payments')->where('restaurant_id', $restaurantId)
            ->where('takeaway_order_id', $order->id)->orderBy('id');
        $paid = $lockPayments
            ? (int) $payments->lockForUpdate()->get(['amount_millimes'])->sum('amount_millimes')
            : (int) $payments->sum('amount_millimes');

        return ['paid_millimes' => $paid, 'due_millimes' => max(0, (int) $order->total_millimes - $paid)];
    }
}
