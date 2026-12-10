<?php

namespace App\Http\Controllers;

use App\Support\SaasEntitlements;
use App\Support\TableZoneProductPricing;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

class FloorPlanController extends Controller
{
    private function tenant(Request $request): int
    {
        $user = $request->user();
        abort_unless($user && $user->role === 'owner' && $user->restaurant_id && $user->tokenCan('business'), 403);

        $restaurantId = (int) $user->restaurant_id;
        abort_unless(DB::table('restaurants')->where('id', $restaurantId)->where('active', true)->exists(),
            403, 'Restaurant désactivé.');

        return $restaurantId;
    }

    private function requireStorage(): void
    {
        abort_unless(Schema::hasTable('table_zones')
            && Schema::hasColumn('dining_tables', 'zone_id')
            && Schema::hasColumn('dining_tables', 'layout_x')
            && Schema::hasColumn('dining_tables', 'layout_y'), 503,
            'Le plan de salle n’est pas encore installé.');
    }

    private function lockActiveRestaurant(int $restaurantId): void
    {
        $restaurant = DB::table('restaurants')->where('id', $restaurantId)->lockForUpdate()->first();
        abort_unless($restaurant && $restaurant->active, 403, 'Restaurant désactivé.');
    }

    public function createZone(Request $request)
    {
        $restaurantId = $this->tenant($request);
        $this->requireStorage();
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80', Rule::unique('table_zones')->where('restaurant_id', $restaurantId)],
            'branch_id' => ['present', 'nullable', 'integer', Rule::exists('restaurant_branches', 'id')
                ->where('restaurant_id', $restaurantId)->where('active', true)],
            'color' => ['required', 'regex:/^#[0-9a-fA-F]{6}$/'],
        ]);

        $zoneId = DB::transaction(function () use ($restaurantId, $data): int {
            $this->lockActiveRestaurant($restaurantId);
            $branchId = $data['branch_id'] === null ? null : (int) $data['branch_id'];
            if ($branchId !== null) {
                SaasEntitlements::requireFeature($restaurantId, 'multi_branch');
                $branch = DB::table('restaurant_branches')->where('restaurant_id', $restaurantId)
                    ->where('id', $branchId)->where('active', true)->lockForUpdate()->first();
                abort_unless($branch, 422, 'La succursale sélectionnée est inactive.');
            }

            return (int) DB::table('table_zones')->insertGetId([
                'restaurant_id' => $restaurantId,
                'branch_id' => $branchId,
                'name' => $data['name'],
                'color' => $data['color'],
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        return response()->json(['id' => $zoneId], 201);
    }

    public function updateZone(Request $request, int $zoneId)
    {
        $restaurantId = $this->tenant($request);
        $this->requireStorage();
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:80', Rule::unique('table_zones')
                ->where('restaurant_id', $restaurantId)->ignore($zoneId)],
            'color' => ['sometimes', 'required', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'sort_order' => ['sometimes', 'required', 'integer', 'min:0', 'max:1000'],
        ]);
        abort_if($data === [], 422, 'Aucun changement fourni.');

        DB::transaction(function () use ($restaurantId, $zoneId, $data): void {
            $this->lockActiveRestaurant($restaurantId);
            $zone = DB::table('table_zones')->where('restaurant_id', $restaurantId)
                ->where('id', $zoneId)->lockForUpdate()->first();
            abort_unless($zone, 404);
            DB::table('table_zones')->where('restaurant_id', $restaurantId)->where('id', $zoneId)
                ->update($data + ['updated_at' => now()]);
        });

        return response()->noContent();
    }

    public function deleteZone(Request $request, int $zoneId)
    {
        $restaurantId = $this->tenant($request);
        $this->requireStorage();

        DB::transaction(function () use ($restaurantId, $zoneId): void {
            $this->lockActiveRestaurant($restaurantId);
            $zone = DB::table('table_zones')->where('restaurant_id', $restaurantId)
                ->where('id', $zoneId)->lockForUpdate()->first();
            abort_unless($zone, 404);

            abort_if(DB::table('dining_tables')->where('restaurant_id', $restaurantId)
                ->where('zone_id', $zoneId)->whereNotNull('visit_id')->exists(), 409,
                'Fermez les sessions des tables de cette zone avant de la supprimer.');

            DB::table('dining_tables')->where('restaurant_id', $restaurantId)->where('zone_id', $zoneId)
                ->update(['zone_id' => null, 'layout_x' => null, 'layout_y' => null, 'updated_at' => now()]);
            if (Schema::hasTable('table_zone_product_prices')) {
                DB::table('table_zone_product_prices')->where('zone_id', $zoneId)->delete();
            }
            DB::table('table_zones')->where('restaurant_id', $restaurantId)->where('id', $zoneId)->delete();
        });

        return response()->noContent();
    }

    public function setZoneProductPrice(Request $request, int $zoneId, int $productId)
    {
        $restaurantId = $this->tenant($request);
        abort_unless(Schema::hasTable('table_zone_product_prices'), 503,
            'Les prix par zone ne sont pas encore installés.');
        $data = $request->validate([
            'price_millimes' => ['present', 'nullable', 'integer', 'min:0', 'max:10000000'],
        ]);

        DB::transaction(function () use ($restaurantId, $zoneId, $productId, $data): void {
            $this->lockActiveRestaurant($restaurantId);
            $zone = DB::table('table_zones')->where('restaurant_id', $restaurantId)
                ->where('id', $zoneId)->where('active', true)->lockForUpdate()->first();
            abort_unless($zone, 404);
            $product = DB::table('menu_products')->where('restaurant_id', $restaurantId)
                ->where('id', $productId)->lockForUpdate()->first();
            abort_unless($product, 404);

            if ($data['price_millimes'] === null) {
                DB::table('table_zone_product_prices')->where('zone_id', $zoneId)
                    ->where('product_id', $productId)->delete();
                return;
            }

            $now = now();
            $existing = DB::table('table_zone_product_prices')->where('zone_id', $zoneId)
                ->where('product_id', $productId)->lockForUpdate()->first();
            if ($existing) {
                DB::table('table_zone_product_prices')->where('id', $existing->id)->update([
                    'price_millimes' => (int) $data['price_millimes'], 'updated_at' => $now,
                ]);
            } else {
                DB::table('table_zone_product_prices')->insert([
                    'zone_id' => $zoneId, 'product_id' => $productId,
                    'price_millimes' => (int) $data['price_millimes'], 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        });

        return response()->noContent();
    }

    public function placeTable(Request $request, int $tableId)
    {
        $restaurantId = $this->tenant($request);
        $this->requireStorage();
        $data = $request->validate([
            'zone_id' => ['present', 'nullable', 'integer', Rule::exists('table_zones', 'id')
                ->where('restaurant_id', $restaurantId)->where('active', true)],
            'layout_x' => ['present', 'nullable', 'integer', 'between:0,3'],
            'layout_y' => ['present', 'nullable', 'integer', 'between:0,5'],
        ]);

        abort_unless(($data['layout_x'] === null) === ($data['layout_y'] === null), 422,
            'Indiquez les deux coordonnées ou aucune.');
        abort_if($data['zone_id'] === null && $data['layout_x'] !== null, 422,
            'Une position doit appartenir à une zone.');

        DB::transaction(function () use ($restaurantId, $tableId, $data): void {
            $this->lockActiveRestaurant($restaurantId);
            $table = DB::table('dining_tables')->where('restaurant_id', $restaurantId)
                ->where('id', $tableId)->lockForUpdate()->first();
            abort_unless($table, 404);
            abort_if($table->visit_id !== null, 409, 'Fermez la session avant de modifier le plan.');

            $zoneId = $data['zone_id'] === null ? null : (int) $data['zone_id'];
            if ($zoneId !== null) {
                $zone = DB::table('table_zones')->where('restaurant_id', $restaurantId)
                    ->where('id', $zoneId)->where('active', true)->lockForUpdate()->first();
                abort_unless($zone, 404);
                $tableBranchId = $table->branch_id === null ? null : (int) $table->branch_id;
                $zoneBranchId = $zone->branch_id === null ? null : (int) $zone->branch_id;
                abort_unless($tableBranchId === $zoneBranchId, 422,
                    'La zone et la table doivent appartenir au même périmètre de succursale.');

                if ($data['layout_x'] !== null) {
                    $occupied = DB::table('dining_tables')->where('restaurant_id', $restaurantId)
                        ->where('zone_id', $zoneId)->where('layout_x', $data['layout_x'])
                        ->where('layout_y', $data['layout_y'])->where('id', '!=', $tableId)->exists();
                    abort_if($occupied, 409, 'Cet emplacement est déjà occupé dans la zone.');
                }
            }

            DB::table('dining_tables')->where('restaurant_id', $restaurantId)->where('id', $tableId)->update([
                'zone_id' => $zoneId,
                'layout_x' => $data['layout_x'],
                'layout_y' => $data['layout_y'],
                'updated_at' => now(),
            ]);
        });

        return response()->noContent();
    }
}
