<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Carbon;

final class SaasEntitlements
{
    /** A restaurant with no subscription record is a legacy installation and retains current access. */
    public static function requireFeature(int $restaurantId, string $feature): void
    {
        if (config('edition.mode') === 'lite') {
            abort_unless($feature === 'thermal_printing', 403);

            return;
        }

        $licenseMode = (string) config('saas.license.mode', 'subscription');
        if ($licenseMode === 'signed_grant') {
            abort_unless(config('pack08.installation_role') === 'branch'
                && app(SaasLicenseGrants::class)->allowsFeature($restaurantId, $feature), 403,
                'A valid signed offline license is required for this feature.');

            return;
        }
        abort_unless($licenseMode === 'subscription', 503, 'SaaS license mode is not configured.');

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
        abort_unless(in_array($status, ['trial', 'active', 'past_due', 'cancelled'], true), 403,
            'L’abonnement doit être actif pour utiliser cette fonction.');

        if ($status === 'trial') {
            abort_unless($subscription->trial_ends_at && now()->lte($subscription->trial_ends_at), 403,
                'La période d’essai est terminée.');
        } elseif ($status === 'past_due') {
            abort_unless(!$subscription->period_starts_at || now()->gte($subscription->period_starts_at), 403,
                'La période de licence n’a pas encore commencé.');
            $graceDays = (int) config('saas.lifecycle.grace_days', 0);
            $graceEndsAt = $subscription->period_ends_at
                ? Carbon::parse($subscription->period_ends_at)->addDays(max(0, min(90, $graceDays)))
                : null;
            abort_unless($graceEndsAt && now()->lte($graceEndsAt), 403,
                'La période de grâce de l’abonnement est terminée.');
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
