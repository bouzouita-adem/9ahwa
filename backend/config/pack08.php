<?php

return [
    // Each installation must identify its authority boundary explicitly in deployment config.
    'installation_role' => env('RESTOFLOW_SYNC_INSTALLATION_ROLE', 'branch'),
    'sync_device_token' => env('RESTOFLOW_SYNC_DEVICE_TOKEN', ''),
    'sync_cloud_url' => env('RESTOFLOW_SYNC_CLOUD_URL', ''),
];
