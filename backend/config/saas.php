<?php

$licenseMode = (string) env('RESTOFLOW_SAAS_LICENSE_MODE', 'subscription');
$verificationKeys = json_decode((string) env('RESTOFLOW_SAAS_LICENSE_PUBLIC_KEYS', '{}'), true);

return [
    'onboarding' => [
        // Zero-day trial is intentionally the default until a commercial offer is approved.
        'default_trial_days' => min(365, max(0, (int) env('RESTOFLOW_SAAS_DEFAULT_TRIAL_DAYS', 0))),
        'default_plan_slug' => (string) env('RESTOFLOW_SAAS_DEFAULT_PLAN_SLUG', 'basic'),
    ],
    'lifecycle' => [
        // Grace is explicit, bounded, and disabled by default until configured.
        'grace_days' => min(90, max(0, (int) env('RESTOFLOW_SAAS_GRACE_DAYS', 0))),
    ],
    'license' => [
        // Legacy subscription checks remain active until signed grants are explicitly configured.
        'mode' => in_array($licenseMode, ['subscription', 'signed_grant'], true) ? $licenseMode : 'invalid',
        'issuer_id' => (string) env('RESTOFLOW_SAAS_LICENSE_ISSUER_ID', ''),
        'active_key_id' => (string) env('RESTOFLOW_SAAS_LICENSE_ACTIVE_KEY_ID', ''),
        'signing_private_key_path' => (string) env('RESTOFLOW_SAAS_LICENSE_PRIVATE_KEY_PATH', ''),
        'verification_keys' => is_array($verificationKeys) ? $verificationKeys : [],
        'max_grant_days' => min(30, max(1, (int) env('RESTOFLOW_SAAS_LICENSE_MAX_DAYS', 7))),
        'clock_skew_seconds' => min(600, max(0, (int) env('RESTOFLOW_SAAS_LICENSE_CLOCK_SKEW_SECONDS', 120))),
    ],
];
