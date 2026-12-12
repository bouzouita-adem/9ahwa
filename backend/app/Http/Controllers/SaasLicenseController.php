<?php

namespace App\Http\Controllers;

use App\Exceptions\LicenseSigningUnavailable;
use App\Support\SaasLicenseGrants;
use App\Support\Sync\SyncDeviceAuthenticator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class SaasLicenseController extends Controller
{
    public function issue(Request $request): JsonResponse
    {
        abort_unless(config('pack08.installation_role') === 'cloud', 404);
        $data = $request->validate(['request_id' => ['required', 'uuid']]);
        $device = app(SyncDeviceAuthenticator::class)->authenticate($request);
        try {
            $result = app(SaasLicenseGrants::class)->issueForDevice($device, $data['request_id']);
        } catch (LicenseSigningUnavailable) {
            abort(503, 'Signed offline licensing is not configured on this cloud installation.');
        }

        return response()->json($result, $result['duplicate'] ? 200 : 201)
            ->header('Cache-Control', 'no-store, private');
    }

    public function apply(Request $request): JsonResponse
    {
        abort_unless(config('pack08.installation_role') === 'branch', 404);
        $data = $request->validate([
            'request_id' => ['required', 'uuid'],
            'grant' => ['required', 'string', 'max:32768'],
        ]);
        $device = app(SyncDeviceAuthenticator::class)->authenticate($request);
        $result = app(SaasLicenseGrants::class)->applyForDevice($device, $data['request_id'], $data['grant']);

        return response()->json($result, $result['duplicate'] ? 200 : 201)
            ->header('Cache-Control', 'no-store, private');
    }
}
