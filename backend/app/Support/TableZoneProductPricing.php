<?php

namespace App\Support;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class TableZoneProductPricing
{
    /** Apply exact zone prices after the existing restaurant/branch price. */
    public static function apply(Collection $products, int $restaurantId, ?int $zoneId, bool $lock = false): Collection
    {
        if ($zoneId === null || $products->isEmpty() || !Schema::hasTable('table_zone_product_prices')) {
            return $products;
        }

        $ids = $products->pluck('id')->map(static fn ($id): int => (int) $id)->all();
        $query = DB::table('table_zone_product_prices as price')
            ->join('table_zones as zone', 'zone.id', '=', 'price.zone_id')
            ->where('zone.restaurant_id', $restaurantId)->where('zone.id', $zoneId)
            ->whereIn('price.product_id', $ids)->orderBy('price.product_id');
        if ($lock) $query->lockForUpdate();
        $prices = $query->get(['price.product_id', 'price.price_millimes'])->keyBy('product_id');

        return $products->map(static function (object $product) use ($prices): object {
            $price = $prices->get((int) $product->id);
            if (!$price) return $product;
            $effective = clone $product;
            $effective->price_millimes = (int) $price->price_millimes;
            return $effective;
        });
    }

    /** @return array<int,int> */
    public static function overrides(int $restaurantId, int $zoneId): array
    {
        if (!Schema::hasTable('table_zone_product_prices')) return [];
        return DB::table('table_zone_product_prices as price')
            ->join('table_zones as zone', 'zone.id', '=', 'price.zone_id')
            ->where('zone.restaurant_id', $restaurantId)->where('zone.id', $zoneId)
            ->orderBy('price.product_id')->pluck('price.price_millimes', 'price.product_id')
            ->map(static fn ($value): int => (int) $value)->all();
    }
}
