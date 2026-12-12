<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class FinancialAuditController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        abort_unless($user && $user->restaurant_id && $user->is_active
            && $user->tokenCan('business') && in_array($user->role, ['owner', 'manager', 'accountant'], true), 403);
        $restaurant = (int) $user->restaurant_id;
        abort_unless(DB::table('restaurants')->where('id', $restaurant)->where('active', true)->exists(), 403);

        $page = DB::table('financial_audit_events as e')
            ->join('users as actor', 'actor.id', '=', 'e.actor_id')
            ->leftJoin('users as approver', 'approver.id', '=', 'e.approver_id')
            ->leftJoin('users as subject_user', function ($join) {
                $join->on('subject_user.id', '=', 'e.subject_id')
                    ->where('e.subject_type', '=', 'user');
            })
            ->where('e.restaurant_id', $restaurant)
            ->orderByDesc('e.created_at')->orderByDesc('e.id')
            ->paginate(25, [
                'e.id', 'e.event_type', 'e.subject_type', 'e.subject_id', 'e.amount_millimes',
                'e.details', 'e.created_at', 'actor.name as actor_name', 'approver.name as approver_name',
                'subject_user.name as subject_name',
            ]);

        $page->getCollection()->transform(function ($event) {
            $event->details = json_decode($event->details, true) ?? [];
            return $event;
        });

        return $page;
    }
}
