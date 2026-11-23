<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/** Cash amounts are integer millimes; transfers do not create sales. */
final class CashLedger
{
    public static function ensureDefaultDrawer(int $restaurantId): object
    {
        $drawer = DB::table('cash_drawers')->where('restaurant_id', $restaurantId)
            ->where('is_default', true)->first();
        if ($drawer) return $drawer;

        // Restaurant rows are locked by mutating endpoints; unique name additionally
        // protects races where a new restaurant is accessed for the first time.
        DB::table('cash_drawers')->insertOrIgnore([
            'restaurant_id' => $restaurantId, 'name' => 'Caisse principale',
            'is_default' => true, 'active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        return DB::table('cash_drawers')->where('restaurant_id', $restaurantId)
            ->where('is_default', true)->firstOrFail();
    }

    public static function balance(int $restaurantId, int $drawerId): int
    {
        $cash = (int) DB::table('table_payments')->where('restaurant_id', $restaurantId)
            ->where('cash_drawer_id', $drawerId)->where('method', 'cash')
            ->sum('amount_millimes');
        $incoming = (int) DB::table('cash_movements')->where('restaurant_id', $restaurantId)
            ->where('target_drawer_id', $drawerId)->sum('amount_millimes');
        $outgoing = (int) DB::table('cash_movements')->where('restaurant_id', $restaurantId)
            ->where('source_drawer_id', $drawerId)->sum('amount_millimes');

        return $cash + $incoming - $outgoing;
    }
}
