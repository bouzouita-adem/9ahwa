<?php

namespace App\Support;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class BranchProductCustomization
{
    /**
     * Apply one branch's optional display, price, and availability overrides to
     * restaurant-owned product snapshots. The base product remains authoritative
     * when the branch has no override.
     */
    public static function apply(Collection $products, ?int $branchId, bool $lockOverrides = false): Collection
    {
        if ($branchId === null || $products->isEmpty() || !Schema::hasTable('branch_product_overrides')) {
            return $products;
        }

        $productIds = $products->pluck('id')->map(static fn ($id): int => (int) $id)->all();
        $query = DB::table('branch_product_overrides')->where('branch_id', $branchId)
            ->whereIn('product_id', $productIds)->orderBy('product_id');
        if ($lockOverrides) $query->lockForUpdate();
        $overrides = $query->get()->keyBy(static fn (object $row): int => (int) $row->product_id);

        return $products->map(static function (object $product) use ($overrides): object {
            $override = $overrides->get((int) $product->id);
            if (!$override) return $product;

            $effective = clone $product;
            if ($override->name_override !== null) $effective->name = $override->name_override;
            if ($override->description_override !== null) $effective->description = $override->description_override;
            if ($override->price_override_millimes !== null) {
                $effective->price_millimes = (int) $override->price_override_millimes;
            }
            if ($override->available_override !== null) {
                $effective->available = (bool) $override->available_override;
            }
            return $effective;
        });
    }

    /** Attach the branch overrides needed by the Takeaway order-entry UI. */
    public static function overridesByProduct(array $branchIds, array $productIds): Collection
    {
        if ($branchIds === [] || $productIds === [] || !Schema::hasTable('branch_product_overrides')) {
            return collect();
        }

        return DB::table('branch_product_overrides')->whereIn('branch_id', $branchIds)
            ->whereIn('product_id', $productIds)->get()->groupBy('product_id');
    }
}
