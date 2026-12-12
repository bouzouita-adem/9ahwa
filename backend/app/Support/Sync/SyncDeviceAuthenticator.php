<?php

namespace App\Support\Sync;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Resolves a live sync-device bearer token to its current tenant and branch authority. */
final class SyncDeviceAuthenticator
{
    public function authenticate(Request $request): object
    {
        $token = $request->bearerToken();
        abort_unless(is_string($token) && preg_match('/^[a-f0-9]{64}$/', $token) === 1, 401,
            'Invalid sync credentials.');
        $device = DB::table('sync_devices')->where('token_hash', hash('sha256', $token))
            ->where('status', 'active')->whereNotNull('installation_uuid')->first();
        abort_unless($device, 401, 'Invalid sync credentials.');
        $branch = DB::table('restaurant_branches')->where('id', $device->branch_id)
            ->where('restaurant_id', $device->restaurant_id)->where('active', true)->first();
        abort_unless($branch, 403, 'Sync scope is not authorized.');

        return $device;
    }
}
