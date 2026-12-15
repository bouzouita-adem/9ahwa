<?php

$lite = env('RESTOFLOW_EDITION') === 'lite';

return [
    // Each installation must identify its authority boundary explicitly in deployment config.
    'installation_role' => $lite ? 'standalone' : env('RESTOFLOW_SYNC_INSTALLATION_ROLE', 'branch'),
    'sync_device_token' => env('RESTOFLOW_SYNC_DEVICE_TOKEN', ''),
    'sync_cloud_url' => env('RESTOFLOW_SYNC_CLOUD_URL', ''),
    'sync_stale_after_minutes' => max(1, (int) env('RESTOFLOW_SYNC_STALE_AFTER_MINUTES', 1440)),
    'alert_email' => filter_var((string) env('RESTOFLOW_PACK08_ALERT_EMAIL', ''), FILTER_VALIDATE_EMAIL) ?: null,
    'backups' => [
        'enabled' => ! $lite && filter_var(env('RESTOFLOW_BACKUPS_ENABLED', false), FILTER_VALIDATE_BOOL),
        'directory' => env('RESTOFLOW_BACKUP_DIRECTORY', ''),
        'source_connection' => env('RESTOFLOW_BACKUP_SOURCE_CONNECTION', ''),
        'allowed_source_databases' => array_values(array_filter(array_map('trim', explode(',',
            (string) env('RESTOFLOW_BACKUP_ALLOWED_DATABASES', ''))))),
        'allowed_restore_connections' => array_values(array_filter(array_map('trim', explode(',',
            (string) env('RESTOFLOW_BACKUP_RESTORE_CONNECTIONS', ''))))),
        'max_snapshot_bytes' => max(1048576, (int) env('RESTOFLOW_BACKUP_MAX_SNAPSHOT_BYTES', 33554432)),
        'max_archive_bytes' => max(1048576, (int) env('RESTOFLOW_BACKUP_MAX_ARCHIVE_BYTES', 67108864)),
        'schedule_time' => preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', (string) env('RESTOFLOW_BACKUP_SCHEDULE_TIME', '02:15')) === 1
            ? (string) env('RESTOFLOW_BACKUP_SCHEDULE_TIME', '02:15') : '02:15',
        'audit_time' => preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', (string) env('RESTOFLOW_BACKUP_AUDIT_TIME', '03:00')) === 1
            ? (string) env('RESTOFLOW_BACKUP_AUDIT_TIME', '03:00') : '03:00',
        'max_audit_archives' => min(10000, max(1, (int) env('RESTOFLOW_BACKUP_MAX_AUDIT_ARCHIVES', 1000))),
    ],
];
