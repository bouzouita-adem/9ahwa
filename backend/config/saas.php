<?php

return [
    'onboarding' => [
        // Zero-day trial is intentionally the default until a commercial offer is approved.
        'default_trial_days' => min(365, max(0, (int) env('RESTOFLOW_SAAS_DEFAULT_TRIAL_DAYS', 0))),
        'default_plan_slug' => (string) env('RESTOFLOW_SAAS_DEFAULT_PLAN_SLUG', 'basic'),
        // No grace is granted for past_due, suspended, or expired subscriptions.
        'grace_days' => 0,
    ],
];
