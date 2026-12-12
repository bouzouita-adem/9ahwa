<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class SubscriptionNoticeController
{
    public function index(Request $request): array
    {
        $user = $request->user();
        abort_unless($user && $user->role === 'owner' && $user->restaurant_id
            && $user->is_active && $user->tokenCan('business'), 403);
        abort_unless(Schema::hasTable('saas_subscription_notices'), 503,
            'Les notifications d’abonnement ne sont pas encore installées.');

        $restaurantId = (int) $user->restaurant_id;
        abort_unless(DB::table('restaurants')->where('id', $restaurantId)
            ->where('active', true)->exists(), 403);

        $page = DB::table('saas_subscription_notices')
            ->where('restaurant_id', $restaurantId)
            ->orderByDesc('id')
            ->paginate(20);

        return [
            'data' => $page->getCollection()->map(static fn (object $notice): array => [
                'id' => (int) $notice->id,
                'event_type' => $notice->event_type,
                'from_status' => $notice->from_status,
                'to_status' => $notice->to_status,
                'created_at' => $notice->created_at,
            ])->all(),
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
        ];
    }
}
