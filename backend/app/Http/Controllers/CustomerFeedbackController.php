<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CustomerFeedbackController extends Controller
{
    private function requireStorage(): void
    {
        abort_unless(Schema::hasTable('restaurant_order_feedback'), 503,
            'Les avis clients ne sont pas encore installés.');
    }

    public function submit(Request $request)
    {
        $this->requireStorage();
        $data = $request->validate([
            'token' => ['required', 'string', 'regex:/^[0-9a-f]{64}$/'],
            'rating' => ['required', 'integer', 'between:1,5'],
        ]);
        $tokenHash = hash('sha256', $data['token']);

        $result = DB::transaction(function () use ($tokenHash, $data): array {
            $order = DB::table('restaurant_orders as customer_order')
                ->join('restaurants as restaurant', 'restaurant.id', '=', 'customer_order.restaurant_id')
                ->where('customer_order.tracking_hash', $tokenHash)->where('restaurant.active', true)
                ->lockForUpdate()->first(['customer_order.id', 'customer_order.restaurant_id', 'customer_order.status']);
            abort_unless($order, 404);
            abort_unless($order->status === 'served', 409,
                'Vous pourrez donner votre avis après le service de la commande.');

            $existing = DB::table('restaurant_order_feedback')
                ->where('restaurant_id', $order->restaurant_id)->where('order_id', $order->id)
                ->lockForUpdate()->first();
            if ($existing) {
                abort_unless((int) $existing->rating === (int) $data['rating'], 409,
                    'Un avis a déjà été enregistré pour cette commande.');
                return ['submitted' => true, 'rating' => (int) $existing->rating, 'created' => false];
            }

            DB::table('restaurant_order_feedback')->insert([
                'restaurant_id' => $order->restaurant_id,
                'order_id' => $order->id,
                'rating' => (int) $data['rating'],
                'submitted_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return ['submitted' => true, 'rating' => (int) $data['rating'], 'created' => true];
        });

        return response()->json($result, $result['created'] ? 201 : 200);
    }

    public function summary(Request $request): array
    {
        $user = $request->user();
        abort_unless($user && $user->role === 'owner' && $user->restaurant_id && $user->tokenCan('business'), 403);
        $restaurantId = (int) $user->restaurant_id;
        abort_unless(DB::table('restaurants')->where('id', $restaurantId)->where('active', true)->exists(),
            403, 'Restaurant désactivé.');
        $this->requireStorage();

        $since = now()->subDays(30);
        $query = DB::table('restaurant_order_feedback')->where('restaurant_id', $restaurantId)
            ->where('submitted_at', '>=', $since);
        $total = (int) (clone $query)->count();
        $average = (float) ((clone $query)->avg('rating') ?? 0);
        $distribution = (clone $query)->select('rating', DB::raw('COUNT(*) as count'))
            ->groupBy('rating')->orderBy('rating')->get()
            ->map(static fn (object $row): array => ['rating' => (int) $row->rating, 'count' => (int) $row->count])
            ->all();

        return ['period_days' => 30, 'total' => $total, 'average' => round($average, 1),
            'distribution' => $distribution];
    }
}
