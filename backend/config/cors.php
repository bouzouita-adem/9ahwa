<?php

/*
|--------------------------------------------------------------------------
| Cross-Origin Resource Sharing (CORS) Configuration
|--------------------------------------------------------------------------
|
| Allowed origins must be explicitly listed. Wildcard '*' is never used
| as the production default because CORS is not a substitute for API
| authorization; listing origins only prevents browsers from leaking
| credentials or response bodies cross-site — the API authorization layer
| (Sanctum tokens + role checks) remains the authoritative guard.
|
| Development (loopback):
|   Three Vite dev servers share the same API reverse-proxy; all three
|   loopback ports are allowed by default.
|
| Local-network / offline deployments (restaurant LAN):
|   Set CORS_ALLOWED_ORIGINS to the actual IP or hostname of each SPA.
|   Example:
|     CORS_ALLOWED_ORIGINS=http://192.168.1.50:5173,http://192.168.1.50:5174,http://192.168.1.50:5175
|   Or with a fixed local hostname (recommended for LAN stability):
|     CORS_ALLOWED_ORIGINS=http://restoflow.local:5173,http://restoflow.local:5174,http://restoflow.local:5175
|
| Production (internet):
|   CORS_ALLOWED_ORIGINS=https://menu.restoflow.tn,https://app.restoflow.tn,https://admin.restoflow.tn
|
*/

$raw = env('CORS_ALLOWED_ORIGINS', 'http://127.0.0.1:5173,http://127.0.0.1:5174,http://127.0.0.1:5175');

$origins = array_values(array_unique(array_filter(
    array_map('trim', explode(',', (string) $raw)),
    fn (string $origin) => preg_match('#\Ahttps?://(?:[a-z0-9.-]+|\[[a-f0-9:.]+\])(?::[0-9]{1,5})?\z#i', $origin) === 1
)));

return [

    'paths' => ['api/*'],

    'allowed_methods' => ['GET', 'POST', 'PATCH', 'DELETE', 'OPTIONS'],

    'allowed_origins' => $origins,

    'allowed_origins_patterns' => [],

    'allowed_headers' => [
        'Content-Type',
        'Authorization',
        'Accept',
        'X-Requested-With',
    ],

    'exposed_headers' => [],

    'max_age' => 600,          // 10-minute preflight cache

    'supports_credentials' => false,  // tokens are Bearer, not cookies

];
