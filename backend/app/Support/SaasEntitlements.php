<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class SaasEntitlements
{
    /** A restaurant with no subscription record is a legacy installation and retains current access. */
    public static function requireFeature(int $restaurantId, string $feature): void
    {
        // During an additive rollout, old installations may receive the code before
        // the SaaS tables. Preserve their existing optional-feature behavior until
        // the migration is installed; no subscription means legacy access.
        if (!Schema::hasTable('restaurant_subscriptions')) return;

        $subscription = DB::table('restaurant_subscriptions as subscription')
            ->leftJoin('subscription_plans as plan', 'plan.id', '=', 'subscription.plan_id')
            ->where('subscription.restaurant_id', $restaurantId)
            ->first(['subscription.status', 'subscription.trial_ends_at', 'subscription.period_ends_at',
                'subscription.period_starts_at', 'subscription.feature_overrides', 'plan.feature_flags']);

        if (!$subscription) return;

        $status = (string) $subscription->status;
        abort_unless(in_array($status, ['trial', 'active', 'cancelled'], true), 403,
            'L’abonnement doit être actif pour utiliser cette fonction.');

        if ($status === 'trial') {
            abort_unless($subscription->trial_ends_at && now()->lte($subscription->trial_ends_at), 403,
                'La période d’essai est terminée.');
        } else {
            abort_unless(!$subscription->period_starts_at || now()->gte($subscription->period_starts_at), 403,
                'La période de licence n’a pas encore commencé.');
            // A cancelled subscription retains access through the paid period end.
            abort_unless($subscription->period_ends_at && now()->lte($subscription->period_ends_at), 403,
                'La période de licence est terminée.');
        }

        $planFlags = json_decode((string) $subscription->feature_flags, true);
        $overrides = $subscription->feature_overrides === null
            ? [] : json_decode((string) $subscription->feature_overrides, true);
        $enabled = is_array($overrides) && array_key_exists($feature, $overrides)
            ? $overrides[$feature] === true
            : (is_array($planFlags) && ($planFlags[$feature] ?? false) === true);

        abort_unless($enabled, 403, 'Cette fonction n’est pas incluse dans l’abonnement attribué.');
    }
}
