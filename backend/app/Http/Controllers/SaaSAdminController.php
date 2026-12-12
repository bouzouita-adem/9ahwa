<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\SaasSubscriptionNotices;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

final class SaaSAdminController extends Controller
{
    private const STATUSES = ['trial', 'active', 'past_due', 'suspended', 'cancelled', 'expired'];
    private const FEATURES = [
        'multi_branch', 'thermal_printing', 'advanced_reporting', 'offline_sync',
        'reservations', 'loyalty', 'central_catalog', 'group_reporting',
    ];

    private function administrator(Request $request, bool $lock = false): User
    {
        $authenticated = $request->user();
        abort_unless($authenticated && $authenticated->tokenCan('admin'), 403);
        $query = User::query();
        if ($lock) $query->lockForUpdate();
        $admin = $query->find($authenticated->id);
        abort_unless($admin && $admin->is_active && $admin->role === 'super_admin', 403);
        return $admin;
    }

    private function flags(mixed $flags): array
    {
        if ($flags === null) return [];
        abort_unless(is_array($flags), 422, 'Les fonctions doivent être fournies sous forme de liste.');
        abort_unless(array_diff(array_keys($flags), self::FEATURES) === [], 422,
            'Une clé de fonction est inconnue.');
        foreach ($flags as $enabled) abort_unless(is_bool($enabled), 422,
            'Chaque fonction doit être activée ou désactivée.');
        ksort($flags);
        return $flags;
    }

    private function decodeFlags(?string $json): array
    {
        $decoded = $json === null ? [] : json_decode($json, true);
        return is_array($decoded) ? $decoded : [];
    }

    private function planState(object $plan): array
    {
        return [
            'id' => (int) $plan->id, 'slug' => $plan->slug, 'name' => $plan->name,
            'description' => $plan->description,
            'base_price_millimes' => $plan->base_price_millimes === null ? null : (int) $plan->base_price_millimes,
            'feature_flags' => $this->decodeFlags($plan->feature_flags), 'active' => (bool) $plan->active,
        ];
    }

    private function subscriptionState(?object $subscription): ?array
    {
        if (!$subscription) return null;
        return [
            'id' => (int) $subscription->id,
            'restaurant_id' => (int) $subscription->restaurant_id,
            'plan_id' => $subscription->plan_id === null ? null : (int) $subscription->plan_id,
            'plan_name' => $subscription->plan_name ?? null,
            'plan_slug' => $subscription->plan_slug ?? null,
            'base_price_millimes' => isset($subscription->base_price_millimes)
                ? (int) $subscription->base_price_millimes : null,
            'custom_price_millimes' => $subscription->custom_price_millimes === null
                ? null : (int) $subscription->custom_price_millimes,
            'status' => $subscription->status,
            'trial_ends_at' => $subscription->trial_ends_at,
            'period_starts_at' => $subscription->period_starts_at,
            'period_ends_at' => $subscription->period_ends_at,
            'cancelled_at' => $subscription->cancelled_at,
            'feature_overrides' => $this->decodeFlags($subscription->feature_overrides),
            'updated_at' => $subscription->updated_at,
        ];
    }

    private function subscriptionSnapshot(int $restaurantId): ?array
    {
        $row = DB::table('restaurant_subscriptions as subscription')
            ->leftJoin('subscription_plans as plan', 'plan.id', '=', 'subscription.plan_id')
            ->where('subscription.restaurant_id', $restaurantId)
            ->first(['subscription.*', 'plan.name as plan_name', 'plan.slug as plan_slug',
                'plan.base_price_millimes']);
        return $this->subscriptionState($row);
    }

    public function dashboard(Request $request): array
    {
        $this->administrator($request);
        $restaurants = DB::table('restaurants as restaurant')
            ->leftJoin('restaurant_subscriptions as subscription', 'subscription.restaurant_id', '=', 'restaurant.id')
            ->leftJoin('subscription_plans as plan', 'plan.id', '=', 'subscription.plan_id')
            ->orderByDesc('restaurant.id')
            ->get(['restaurant.id', 'restaurant.name', 'restaurant.slug', 'restaurant.active', 'restaurant.created_at',
                'subscription.id as subscription_id', 'subscription.status as subscription_status',
                'subscription.trial_ends_at', 'subscription.period_starts_at', 'subscription.period_ends_at',
                'subscription.custom_price_millimes',
                'subscription.feature_overrides',
                'plan.name as plan_name', 'plan.slug as plan_slug', 'plan.base_price_millimes']);

        $statusCounts = ['legacy' => 0];
        foreach (self::STATUSES as $status) $statusCounts[$status] = 0;
        foreach ($restaurants as $restaurant) {
            $restaurant->feature_overrides = $this->decodeFlags($restaurant->feature_overrides);
            if (!$restaurant->subscription_id) $statusCounts['legacy']++;
            else $statusCounts[$restaurant->subscription_status] = ($statusCounts[$restaurant->subscription_status] ?? 0) + 1;
            $restaurant->branch_count = (int) DB::table('restaurant_branches')
                ->where('restaurant_id', $restaurant->id)->count();
        }

        return ['status_counts' => $statusCounts, 'restaurants' => $restaurants,
            'feature_keys' => self::FEATURES];
    }

    public function plans(Request $request): array
    {
        $this->administrator($request);
        return DB::table('subscription_plans')->orderBy('id')->get()->map(
            fn (object $plan): array => $this->planState($plan)
        )->all();
    }

    private function catalogItemState(object $item): array
    {
        return ['id' => (int) $item->id, 'slug' => $item->slug, 'name' => $item->name,
            'description' => $item->description, 'station' => $item->station, 'active' => (bool) $item->active];
    }

    private function requireCatalogStorage(): void
    {
        abort_unless(Schema::hasTable('central_catalog_items'), 503,
            'Le catalogue central n’est pas encore installé.');
    }

    public function catalog(Request $request): array
    {
        $this->administrator($request);
        $this->requireCatalogStorage();
        return DB::table('central_catalog_items')->orderBy('name')->get()->map(
            fn (object $item): array => $this->catalogItemState($item)
        )->all();
    }

    private function catalogItemInput(Request $request, ?int $id): array
    {
        $uniqueSlug = Rule::unique('central_catalog_items', 'slug');
        if ($id !== null) $uniqueSlug->ignore($id);
        $data = $request->validate([
            'slug' => ['required', 'alpha_dash:ascii', 'max:80', $uniqueSlug],
            'name' => ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:2000'],
            'station' => ['required', Rule::in(['kitchen', 'bar'])],
            'active' => ['required', 'boolean'],
        ]);
        $data['description'] = $data['description'] ?? null;
        return $data;
    }

    public function createCatalogItem(Request $request): \Illuminate\Http\JsonResponse
    {
        $this->administrator($request);
        $this->requireCatalogStorage();
        $data = $this->catalogItemInput($request, null);
        $id = DB::transaction(function () use ($request, $data): int {
            $admin = $this->administrator($request, true);
            $id = (int) DB::table('central_catalog_items')->insertGetId($data + [
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $state = $this->catalogItemState(DB::table('central_catalog_items')->where('id', $id)->firstOrFail());
            $this->recordAdminEvent((int) $admin->id, null, 'catalog_item', $id,
                'catalog_item_created', null, $state);
            return $id;
        });

        return response()->json(['item' => $this->catalogItemState(
            DB::table('central_catalog_items')->where('id', $id)->firstOrFail())], 201);
    }

    public function updateCatalogItem(Request $request, int $id): array
    {
        $this->administrator($request);
        $this->requireCatalogStorage();
        $data = $this->catalogItemInput($request, $id);
        return DB::transaction(function () use ($request, $id, $data): array {
            $admin = $this->administrator($request, true);
            $item = DB::table('central_catalog_items')->where('id', $id)->lockForUpdate()->first();
            abort_unless($item, 404);
            $before = $this->catalogItemState($item);
            DB::table('central_catalog_items')->where('id', $id)->update($data + ['updated_at' => now()]);
            $after = $this->catalogItemState(DB::table('central_catalog_items')->where('id', $id)->firstOrFail());
            if ($before !== $after) {
                $this->recordAdminEvent((int) $admin->id, null, 'catalog_item', $id,
                    'catalog_item_updated', $before, $after);
            }
            return $after;
        });
    }

    public function groups(Request $request): array
    {
        $this->administrator($request);
        $groups = DB::table('restaurant_groups')->orderBy('name')->get();
        return $groups->map(static function (object $group): array {
            $members = DB::table('restaurants')->where('group_id', $group->id)->orderBy('name')
                ->get(['id', 'name', 'slug', 'active']);
            return ['id' => (int) $group->id, 'name' => $group->name, 'slug' => $group->slug,
                'member_count' => $members->count(), 'members' => $members];
        })->all();
    }

    public function createGroup(Request $request): \Illuminate\Http\JsonResponse
    {
        $this->administrator($request);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'slug' => ['required', 'alpha_dash:ascii', 'max:80', Rule::unique('restaurant_groups', 'slug')],
        ]);
        $group = DB::transaction(function () use ($request, $data): array {
            $admin = $this->administrator($request, true);
            $id = (int) DB::table('restaurant_groups')->insertGetId($data + [
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $state = ['id' => $id, 'name' => $data['name'], 'slug' => $data['slug']];
            $this->recordAdminEvent((int) $admin->id, null, 'group', $id, 'group_created', null, $state);
            return $state;
        });
        return response()->json(['group' => $group], 201);
    }

    public function inviteGroupOwner(Request $request, int $groupId): \Illuminate\Http\JsonResponse
    {
        $this->administrator($request);
        $data = $request->validate([
            'current_password' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
        ]);
        $email = mb_strtolower(trim($data['email']));
        $token = Str::random(64);
        $expiresAt = now()->addDay();

        $invitation = DB::transaction(function () use ($request, $groupId, $data, $email, $token, $expiresAt): array {
            $admin = $this->administrator($request, true);
            abort_unless(Hash::check($data['current_password'], $admin->password), 403,
                'Administrator re-authentication failed.');
            $group = DB::table('restaurant_groups')->where('id', $groupId)->lockForUpdate()->first();
            abort_unless($group, 404);
            abort_if(User::query()->where('email', $email)->exists(), 409,
                'This email address already has an account.');

            DB::table('restaurant_group_owner_invitations')->where('group_id', $groupId)
                ->where('email', $email)->whereNull('accepted_at')->whereNull('revoked_at')
                ->update(['revoked_at' => now(), 'updated_at' => now()]);

            $id = (int) DB::table('restaurant_group_owner_invitations')->insertGetId([
                'group_id' => $groupId, 'email' => $email, 'token_hash' => hash('sha256', $token),
                'created_by' => $admin->id, 'expires_at' => $expiresAt,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->recordAdminEvent((int) $admin->id, null, 'group_owner_invite', $id,
                'group_owner_invited', null, ['group_id' => $groupId,
                    'email_hash' => hash('sha256', $email)], null, hash('sha256', $groupId.'|'.$email));

            return ['id' => $id, 'expires_at' => $expiresAt->toIso8601String()];
        });

        return response()->json(['invitation' => $invitation, 'token' => $token, 'shown_once' => true], 201);
    }

    public function updateGroupMembers(Request $request, int $groupId): array
    {
        $this->administrator($request);
        $data = $request->validate([
            // `present` permits an empty list so an operator can remove every member.
            'restaurant_ids' => ['present', 'array', 'max:1000'],
            'restaurant_ids.*' => ['required', 'integer', 'min:1', 'distinct', 'exists:restaurants,id'],
        ]);
        $desired = array_values(array_unique(array_map('intval', $data['restaurant_ids'])));
        sort($desired, SORT_NUMERIC);

        return DB::transaction(function () use ($request, $groupId, $desired): array {
            $admin = $this->administrator($request, true);
            $group = DB::table('restaurant_groups')->where('id', $groupId)->lockForUpdate()->first();
            abort_unless($group, 404);
            // Lock the complete affected restaurant set in one ascending order. Locking
            // current members first and desired members afterward can invert lock order
            // when a lower-ID restaurant is newly added to a group.
            $current = DB::table('restaurants')->where('group_id', $groupId)->pluck('id')
                ->map(static fn ($id): int => (int) $id)->all();
            $affected = array_values(array_unique(array_merge($current, $desired)));
            sort($affected, SORT_NUMERIC);
            $lockedRestaurants = DB::table('restaurants')->whereIn('id', $affected)->orderBy('id')
                ->lockForUpdate()->get(['id', 'group_id'])->keyBy(static fn (object $row): int => (int) $row->id);
            abort_unless($lockedRestaurants->count() === count($affected), 404);

            foreach ($affected as $restaurantId) {
                $restaurant = $lockedRestaurants->get($restaurantId);
                $previousGroupId = $restaurant->group_id === null ? null : (int) $restaurant->group_id;
                $nextGroupId = in_array($restaurantId, $desired, true) ? $groupId
                    : ($previousGroupId === $groupId ? null : $previousGroupId);
                if ($previousGroupId === $nextGroupId) continue;

                DB::table('restaurants')->where('id', $restaurantId)->update([
                    'group_id' => $nextGroupId, 'updated_at' => now(),
                ]);
                $this->recordAdminEvent((int) $admin->id, $restaurantId, 'group_membership', $restaurantId,
                    $nextGroupId === null ? 'group_member_removed' : 'group_member_assigned',
                    ['group_id' => $previousGroupId], ['group_id' => $nextGroupId]);
            }

            return ['group_id' => $groupId, 'restaurant_ids' => $desired];
        });
    }

    public function groupReport(Request $request, int $groupId): array
    {
        $this->administrator($request);
        $data = $request->validate(['from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d']]);
        $from = isset($data['from']) ? Carbon::parse($data['from'])->startOfDay() : now()->subDays(29)->startOfDay();
        $to = isset($data['to']) ? Carbon::parse($data['to'])->endOfDay() : now()->endOfDay();
        abort_if($from->greaterThan($to) || $from->diffInDays($to) > 366, 422,
            'La période de rapport doit être valide et ne pas dépasser 366 jours.');
        $group = DB::table('restaurant_groups')->where('id', $groupId)->first();
        abort_unless($group, 404);
        $restaurants = DB::table('restaurants')->where('group_id', $groupId)->orderBy('name')->get(['id', 'name', 'slug']);
        $restaurantIds = $restaurants->pluck('id')->map(static fn ($id): int => (int) $id)->all();
        $paymentRows = $restaurantIds === [] ? collect() : DB::table('table_payments')
            ->whereIn('restaurant_id', $restaurantIds)->whereBetween('created_at', [$from, $to])
            ->groupBy('restaurant_id', 'method')->selectRaw('restaurant_id, method, COUNT(*) as payment_count, SUM(amount_millimes) as amount_millimes')
            ->get();

        $byRestaurant = $restaurants->map(static function (object $restaurant) use ($paymentRows): array {
            $rows = $paymentRows->where('restaurant_id', $restaurant->id);
            $methods = ['cash' => ['payment_count' => 0, 'amount_millimes' => 0],
                'card_terminal' => ['payment_count' => 0, 'amount_millimes' => 0],
                'other' => ['payment_count' => 0, 'amount_millimes' => 0]];
            foreach ($rows as $row) {
                $method = in_array($row->method, ['cash', 'card_terminal'], true) ? $row->method : 'other';
                $methods[$method]['payment_count'] += (int) $row->payment_count;
                $methods[$method]['amount_millimes'] += (int) $row->amount_millimes;
            }
            return ['id' => (int) $restaurant->id, 'name' => $restaurant->name, 'slug' => $restaurant->slug,
                'payment_count' => array_sum(array_column($methods, 'payment_count')),
                'amount_millimes' => array_sum(array_column($methods, 'amount_millimes')),
                'methods' => $methods];
        })->all();

        return ['group' => ['id' => (int) $group->id, 'name' => $group->name, 'slug' => $group->slug],
            'from' => $from->toDateString(), 'to' => $to->toDateString(), 'basis' => 'recorded_payments',
            'payment_count' => array_sum(array_column($byRestaurant, 'payment_count')),
            'amount_millimes' => array_sum(array_column($byRestaurant, 'amount_millimes')),
            'restaurants' => $byRestaurant];
    }

    private function planInput(Request $request, ?int $id): array
    {
        $uniqueSlug = Rule::unique('subscription_plans', 'slug');
        if ($id !== null) $uniqueSlug->ignore($id);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'slug' => ['required', 'alpha_dash:ascii', 'max:40', $uniqueSlug],
            'description' => ['nullable', 'string', 'max:255'],
            'base_price_millimes' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'feature_flags' => ['required', 'array'],
            'active' => ['required', 'boolean'],
        ]);
        $data['description'] = $data['description'] ?? null;
        $data['base_price_millimes'] = $data['base_price_millimes'] ?? null;
        $data['feature_flags'] = $this->flags($data['feature_flags']);
        return $data;
    }

    public function createPlan(Request $request): \Illuminate\Http\JsonResponse
    {
        $admin = $this->administrator($request);
        $data = $this->planInput($request, null);
        $id = DB::transaction(function () use ($request, $data): int {
            $admin = $this->administrator($request, true);
            $id = (int) DB::table('subscription_plans')->insertGetId([
                'name' => $data['name'], 'slug' => $data['slug'], 'description' => $data['description'],
                'base_price_millimes' => $data['base_price_millimes'],
                'feature_flags' => json_encode($data['feature_flags'], JSON_THROW_ON_ERROR),
                'active' => $data['active'], 'created_at' => now(), 'updated_at' => now(),
            ]);
            $state = $this->planState(DB::table('subscription_plans')->where('id', $id)->firstOrFail());
            $this->recordAdminEvent((int) $admin->id, null, 'plan', $id, 'plan_created', null, $state);
            return $id;
        });
        return response()->json(['plan' => $this->planState(DB::table('subscription_plans')->where('id', $id)->firstOrFail())], 201);
    }

    public function updatePlan(Request $request, int $id): array
    {
        $admin = $this->administrator($request);
        $data = $this->planInput($request, $id);
        DB::transaction(function () use ($request, $id, $data): void {
            $admin = $this->administrator($request, true);
            $plan = DB::table('subscription_plans')->where('id', $id)->lockForUpdate()->first();
            abort_unless($plan, 404);
            $before = $this->planState($plan);
            DB::table('subscription_plans')->where('id', $id)->update([
                'name' => $data['name'], 'slug' => $data['slug'], 'description' => $data['description'],
                'base_price_millimes' => $data['base_price_millimes'],
                'feature_flags' => json_encode($data['feature_flags'], JSON_THROW_ON_ERROR),
                'active' => $data['active'], 'updated_at' => now(),
            ]);
            $after = $this->planState(DB::table('subscription_plans')->where('id', $id)->firstOrFail());
            if ($before !== $after) {
                $this->recordAdminEvent((int) $admin->id, null, 'plan', $id, 'plan_updated', $before, $after);
            }
        });
        return $this->planState(DB::table('subscription_plans')->where('id', $id)->firstOrFail());
    }

    public function updateSubscription(Request $request, int $restaurantId): array
    {
        $admin = $this->administrator($request);
        $data = $request->validate([
            'request_id' => ['required', 'uuid'],
            'plan_id' => ['nullable', 'integer', 'min:1', 'exists:subscription_plans,id'],
            'custom_price_millimes' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'feature_overrides' => ['nullable', 'array'],
            'status' => ['required', Rule::in(self::STATUSES)],
            'trial_ends_at' => ['nullable', 'date'],
            'period_starts_at' => ['nullable', 'date'],
            'period_ends_at' => ['nullable', 'date'],
        ]);
        $overrides = $this->flags($data['feature_overrides'] ?? null);
        $data['plan_id'] = isset($data['plan_id']) ? (int) $data['plan_id'] : null;
        foreach (['trial_ends_at', 'period_starts_at', 'period_ends_at'] as $dateField) {
            $data[$dateField] = isset($data[$dateField]) ? Carbon::parse($data[$dateField])->toDateTimeString() : null;
        }
        if ($data['status'] === 'trial') {
            abort_unless($data['plan_id'] !== null && $data['trial_ends_at'] !== null
                && Carbon::parse($data['trial_ends_at'])->isFuture(), 422,
                'Un essai exige un plan et une date de fin future.');
        }
        if ($data['status'] === 'active') {
            abort_unless($data['plan_id'] !== null && $data['period_starts_at'] !== null
                && $data['period_ends_at'] !== null && Carbon::parse($data['period_ends_at'])->isFuture()
                && Carbon::parse($data['period_starts_at'])->lessThan(Carbon::parse($data['period_ends_at'])), 422,
                'Un abonnement actif exige un plan et une période cohérente.');
        }
        if ($data['status'] === 'cancelled') {
            abort_unless($data['period_ends_at'] !== null, 422,
                'Une résiliation doit conserver sa date de fin de période.');
        }

        $canonical = [
            'plan_id' => $data['plan_id'], 'custom_price_millimes' => $data['custom_price_millimes'] ?? null,
            'feature_overrides' => $overrides, 'status' => $data['status'],
            'trial_ends_at' => $data['trial_ends_at'], 'period_starts_at' => $data['period_starts_at'],
            'period_ends_at' => $data['period_ends_at'],
        ];
        $payloadHash = hash('sha256', json_encode($canonical, JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($request, $restaurantId, $data, $overrides, $canonical, $payloadHash): array {
            $admin = $this->administrator($request, true);
            $restaurant = DB::table('restaurants')->where('id', $restaurantId)->lockForUpdate()->first();
            abort_unless($restaurant, 404);

            $priorEvent = DB::table('saas_admin_events')->where('restaurant_id', $restaurantId)
                ->where('target_type', 'subscription')->where('request_id', $data['request_id'])->first();
            if ($priorEvent) {
                abort_unless(hash_equals($priorEvent->payload_hash, $payloadHash), 409,
                    'Cette clé de requête a déjà été utilisée pour une autre modification.');
                return ['subscription' => json_decode($priorEvent->after_state, true, 512, JSON_THROW_ON_ERROR),
                    'duplicate' => true];
            }

            $subscription = DB::table('restaurant_subscriptions')->where('restaurant_id', $restaurantId)
                ->lockForUpdate()->first();
            $plan = $data['plan_id'] === null ? null : DB::table('subscription_plans')
                ->where('id', $data['plan_id'])->lockForUpdate()->first();
            if ($data['plan_id'] !== null) {
                abort_unless($plan, 422, 'Plan introuvable.');
                abort_unless($plan->active || ($subscription && (int) $subscription->plan_id === (int) $plan->id),
                    422, 'Un nouveau contrat ne peut pas être attribué à un plan désactivé.');
            }

            $before = $this->subscriptionSnapshot($restaurantId);
            $now = now();
            $values = array_replace($canonical, [
                'feature_overrides' => json_encode($overrides, JSON_THROW_ON_ERROR),
                'cancelled_at' => $data['status'] === 'cancelled' ? ($subscription->cancelled_at ?? $now) : null,
                'updated_by' => (int) $admin->id, 'updated_at' => $now,
            ]);
            if ($subscription) {
                DB::table('restaurant_subscriptions')->where('id', $subscription->id)->update($values);
                $subscriptionId = (int) $subscription->id;
            } else {
                $subscriptionId = (int) DB::table('restaurant_subscriptions')->insertGetId($values + [
                    'restaurant_id' => $restaurantId, 'created_by' => (int) $admin->id, 'created_at' => $now,
                ]);
            }

            $after = $this->subscriptionSnapshot($restaurantId);
            $eventType = !$before ? 'subscription_created'
                : ($before['status'] !== $after['status'] ? 'subscription_status_changed'
                    : ($before['plan_id'] !== $after['plan_id'] ? 'subscription_plan_changed' : 'subscription_terms_changed'));
            $this->recordAdminEvent((int) $admin->id, $restaurantId, 'subscription', $subscriptionId,
                $eventType, $before, $after, $data['request_id'], $payloadHash);
            app(SaasSubscriptionNotices::class)->record(
                $restaurantId,
                $subscriptionId,
                $data['request_id'],
                $eventType,
                $before['status'] ?? null,
                $after['status'],
            );

            return ['subscription' => $after, 'duplicate' => false];
        });
    }

    public function events(Request $request, int $restaurantId): array
    {
        $this->administrator($request);
        abort_unless(DB::table('restaurants')->where('id', $restaurantId)->exists(), 404);
        return DB::table('saas_admin_events as event')
            ->leftJoin('users as actor', 'actor.id', '=', 'event.actor_id')
            ->where('event.restaurant_id', $restaurantId)->orderByDesc('event.id')->limit(100)
            ->get(['event.id', 'event.target_type', 'event.target_id', 'event.event_type',
                'event.before_state', 'event.after_state', 'event.created_at', 'actor.name as actor_name'])
            ->map(static fn (object $event): array => [
                'id' => (int) $event->id, 'target_type' => $event->target_type,
                'target_id' => (int) $event->target_id, 'event_type' => $event->event_type,
                'before' => $event->before_state === null ? null : json_decode($event->before_state, true),
                'after' => $event->after_state === null ? null : json_decode($event->after_state, true),
                'created_at' => $event->created_at, 'actor_name' => $event->actor_name,
            ])->all();
    }

    private function recordAdminEvent(int $actorId, ?int $restaurantId, string $targetType, int $targetId,
        string $eventType, ?array $before, ?array $after, ?string $requestId = null, ?string $payloadHash = null): void
    {
        DB::table('saas_admin_events')->insert([
            'actor_id' => $actorId, 'restaurant_id' => $restaurantId, 'target_type' => $targetType,
            'target_id' => $targetId, 'event_type' => $eventType, 'request_id' => $requestId,
            'payload_hash' => $payloadHash,
            'before_state' => $before === null ? null : json_encode($before, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'after_state' => $after === null ? null : json_encode($after, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'created_at' => now(),
        ]);
    }
}
