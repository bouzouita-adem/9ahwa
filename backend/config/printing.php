<?php

return [
    // Physical output requires an explicit deployment allowlist. Never scan networks.
    'network_enabled' => filter_var(env('RESTOFLOW_PRINTING_NETWORK_ENABLED', false), FILTER_VALIDATE_BOOL),
    'network_cidrs' => array_values(array_filter(array_map('trim', explode(',',
        (string) env('RESTOFLOW_PRINTING_NETWORK_CIDRS', ''))))),
    'connect_timeout_seconds' => max(1, min(5, (int) env('RESTOFLOW_PRINTING_CONNECT_TIMEOUT', 2))),
];
