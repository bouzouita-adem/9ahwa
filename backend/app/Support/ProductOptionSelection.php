<?php

namespace App\Support;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class ProductOptionSelection
{
    /** @return Collection<int, object> */
    public static function availableForOrder(int $restaurantId, int $productId, array $optionIds): Collection
    {
        $ids = array_values(array_unique(array_map('intval', $optionIds)));
        $groups = DB::table('menu_product_option_groups')->where('restaurant_id', $restaurantId)
            ->where('product_id', $productId)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

        $optionColumns = [
            'option.id', 'option.restaurant_id', 'option.product_id', 'option.group_id',
            'option.name', 'option.price_delta_millimes', 'option_group.name as group_name',
        ];
        foreach (['food_information', 'allergen_declarations'] as $field) {
            $optionColumns[] = Schema::hasColumn('menu_product_options', $field)
                ? 'option.'.$field : DB::raw('NULL as '.$field);
        }
        $selected = $ids === [] ? collect() : DB::table('menu_product_options as option')
            ->leftJoin('menu_product_option_groups as option_group', 'option_group.id', '=', 'option.group_id')
            ->where('option.restaurant_id', $restaurantId)->where('option.product_id', $productId)
            ->where('option.available', true)->whereIn('option.id', $ids)->orderBy('option.id')
            ->lockForUpdate()->get($optionColumns);

        abort_unless($selected->count() === count($ids), 422,
            'Une option est indisponible ou ne correspond pas au produit sélectionné.');

        foreach ($selected as $option) {
            if ($option->group_id !== null) {
                abort_unless($groups->has((int) $option->group_id), 422,
                    'Le groupe de cette option ne correspond pas au produit sélectionné.');
            }
        }

        foreach ($groups as $group) {
            $count = $selected->where('group_id', (int) $group->id)->count();
            $max = $group->max_selections === null ? null : (int) $group->max_selections;
            $singleLimit = $group->selection_mode === 'single' ? 1 : null;
            $effectiveMax = $max === null ? $singleLimit : ($singleLimit === null ? $max : min($max, $singleLimit));

            abort_unless($count >= (int) $group->min_selections
                && ($effectiveMax === null || $count <= $effectiveMax), 422,
                'Sélection invalide pour le groupe « '.$group->name.' ».');
        }

        return $selected;
    }
}
