<?php

namespace App\Http\Controllers;

use App\Support\Sync\BranchSyncCipher;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final class SyncFinancialController extends Controller
{
    private const ENVELOPE_KEYS = [
        'event_uuid', 'idempotency_key', 'schema_version', 'restaurant_uuid', 'branch_uuid',
        'branch_sequence', 'source_audit_event_id', 'key_version', 'nonce', 'payload_ciphertext', 'payload_hash',
    ];

    private const PAYLOAD_KEYS = [
        'event_uuid', 'idempotency_key', 'financial_type', 'source_audit_event_id', 'branch_sequence',
        'source_subject_id', 'source_actor_id', 'source_approver_id', 'amount_millimes', 'currency',
        'payment_method', 'movement_kind', 'category', 'source_drawer_id', 'target_drawer_id', 'occurred_at',
    ];

    public function ingest(Request $request, BranchSyncCipher $cipher): JsonResponse
    {
        abort_unless(config('pack08.installation_role') === 'cloud', 404);
        $token = $request->bearerToken();
        abort_unless(is_string($token) && preg_match('/^[a-f0-9]{64}$/', $token) === 1, 401,
            'Invalid sync credentials.');
        $device = DB::table('sync_devices')->where('token_hash', hash('sha256', $token))
            ->where('status', 'active')->first();
        abort_unless($device && $device->installation_uuid, 401, 'Invalid sync credentials.');

        $providedKeys = array_keys($request->all());
        sort($providedKeys);
        $expectedKeys = self::ENVELOPE_KEYS;
        sort($expectedKeys);
        abort_unless($providedKeys === $expectedKeys, 422, 'Financial sync envelope fields are invalid.');

        $data = $request->validate([
            'event_uuid' => ['required', 'uuid'],
            'idempotency_key' => ['required', 'uuid'],
            'schema_version' => ['required', 'integer', 'in:1'],
            'restaurant_uuid' => ['required', 'uuid'],
            'branch_uuid' => ['required', 'uuid'],
            'branch_sequence' => ['required', 'integer', 'min:1'],
            'source_audit_event_id' => ['required', 'integer', 'min:1'],
            'key_version' => ['required', 'integer', 'min:1'],
            'nonce' => ['required', 'string', 'max:32'],
            'payload_ciphertext' => ['required', 'string', 'max:64000'],
            'payload_hash' => ['required', 'regex:/^[a-f0-9]{64}$/'],
        ]);
        $nonce = base64_decode($data['nonce'], true);
        $ciphertext = base64_decode($data['payload_ciphertext'], true);
        abort_unless($nonce !== false && strlen($nonce) === 12
            && $ciphertext !== false && strlen($ciphertext) >= 16, 422, 'Financial sync envelope is invalid.');
        abort_unless(hash_equals(hash('sha256', $data['nonce']."\0".$data['payload_ciphertext']),
            $data['payload_hash']), 422, 'Financial sync envelope integrity check failed.');

        try {
            $payload = $cipher->decryptPayload((int) $device->restaurant_id, (int) $device->branch_id,
                (int) $data['key_version'], $data['nonce'], $data['payload_ciphertext'], $data['payload_hash']);
        } catch (RuntimeException) {
            abort(422, 'Financial sync payload cannot be authenticated.');
        }
        $payloadKeys = array_keys($payload);
        sort($payloadKeys);
        $expectedPayloadKeys = self::PAYLOAD_KEYS;
        sort($expectedPayloadKeys);
        abort_unless($payloadKeys === $expectedPayloadKeys, 422, 'Financial sync payload fields are invalid.');
        $this->validatePayload($payload, $data);

        try {
            $result = DB::transaction(function () use ($data, $payload, $device, $token): array {
                $lockedDevice = DB::table('sync_devices')->where('id', $device->id)
                    ->lockForUpdate()->first();
                abort_unless($lockedDevice && $lockedDevice->status === 'active'
                    && $lockedDevice->installation_uuid === $device->installation_uuid
                    && hash_equals((string) $lockedDevice->token_hash, hash('sha256', $token)), 401,
                    'Invalid sync credentials.');
                $restaurant = DB::table('restaurants')->where('id', $lockedDevice->restaurant_id)
                    ->where('active', true)->where('sync_uuid', $data['restaurant_uuid'])->first();
                $branch = DB::table('restaurant_branches')->where('id', $lockedDevice->branch_id)
                    ->where('restaurant_id', $lockedDevice->restaurant_id)->where('active', true)
                    ->where('sync_uuid', $data['branch_uuid'])->lockForUpdate()->first();
                abort_unless($restaurant && $branch, 403, 'Financial sync scope is not authorized.');

                $existing = DB::table('sync_financial_event_ledger')->where(function ($query) use ($data, $lockedDevice): void {
                    $query->where('event_uuid', $data['event_uuid'])
                        ->orWhere('idempotency_key', $data['idempotency_key'])
                        ->orWhere(function ($scope) use ($data, $lockedDevice): void {
                            $scope->where('branch_id', $lockedDevice->branch_id)
                                ->where(function ($identity) use ($data): void {
                                    $identity->where('branch_sequence', $data['branch_sequence'])
                                        ->orWhere('source_audit_event_id', $data['source_audit_event_id']);
                                });
                        });
                })->lockForUpdate()->first();
                if ($existing) {
                    abort_unless((int) $existing->restaurant_id === (int) $lockedDevice->restaurant_id
                        && (int) $existing->branch_id === (int) $lockedDevice->branch_id
                        && $existing->event_uuid === $data['event_uuid']
                        && $existing->idempotency_key === $data['idempotency_key']
                        && (int) $existing->branch_sequence === (int) $data['branch_sequence']
                        && (int) $existing->source_audit_event_id === (int) $data['source_audit_event_id']
                        && hash_equals((string) $existing->payload_hash, $data['payload_hash']), 409,
                        'Financial event identity conflicts with a prior receipt.');

                    return ['duplicate' => true];
                }

                $lastSequence = (int) DB::table('sync_financial_event_ledger')
                    ->where('branch_id', $lockedDevice->branch_id)->max('branch_sequence');
                abort_unless((int) $data['branch_sequence'] === $lastSequence + 1, 409,
                    'Financial events must be received in branch sequence order.');

                DB::table('sync_financial_event_ledger')->insert([
                    'event_uuid' => $data['event_uuid'], 'idempotency_key' => $data['idempotency_key'],
                    'restaurant_id' => $lockedDevice->restaurant_id, 'branch_id' => $lockedDevice->branch_id,
                    'restaurant_uuid' => $data['restaurant_uuid'], 'branch_uuid' => $data['branch_uuid'],
                    'branch_sequence' => $data['branch_sequence'],
                    'source_audit_event_id' => $data['source_audit_event_id'],
                    'financial_type' => $payload['financial_type'], 'schema_version' => $data['schema_version'],
                    'key_version' => $data['key_version'], 'nonce' => $data['nonce'],
                    'payload_ciphertext' => $data['payload_ciphertext'],
                    'payload_hash' => $data['payload_hash'], 'received_at' => now(),
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                DB::table('sync_devices')->where('id', $lockedDevice->id)->update([
                    'last_seen_at' => now(), 'updated_at' => now(),
                ]);

                return ['duplicate' => false];
            });
        } catch (QueryException $exception) {
            $sqlState = (string) ($exception->errorInfo[0] ?? $exception->getCode());
            if (! in_array($sqlState, ['23000', '23505'], true)) {
                throw $exception;
            }
            $existing = DB::table('sync_financial_event_ledger')->where('event_uuid', $data['event_uuid'])
                ->orWhere('idempotency_key', $data['idempotency_key'])->first();
            abort_unless($existing
                && $existing->event_uuid === $data['event_uuid']
                && $existing->idempotency_key === $data['idempotency_key']
                && (int) $existing->branch_id === (int) $device->branch_id
                && (int) $existing->restaurant_id === (int) $device->restaurant_id
                && hash_equals((string) $existing->payload_hash, $data['payload_hash']), 409,
                'Financial event identity conflicts with a prior receipt.');
            $result = ['duplicate' => true];
        }

        return response()->json([
            'event_uuid' => $data['event_uuid'], 'payload_hash' => $data['payload_hash'],
            'receipt' => $result['duplicate'] ? 'duplicate' : 'durably_received',
        ], $result['duplicate'] ? 200 : 202);
    }

    public function reportWatermark(Request $request): JsonResponse
    {
        abort_unless(config('pack08.installation_role') === 'cloud', 404);
        $token = $request->bearerToken();
        abort_unless(is_string($token) && preg_match('/^[a-f0-9]{64}$/', $token) === 1, 401,
            'Invalid sync credentials.');
        $device = DB::table('sync_devices')->where('token_hash', hash('sha256', $token))
            ->where('status', 'active')->first();
        abort_unless($device && $device->installation_uuid, 401, 'Invalid sync credentials.');

        $providedKeys = array_keys($request->all());
        sort($providedKeys);
        $expectedKeys = ['report_uuid', 'restaurant_uuid', 'branch_uuid', 'last_sequence'];
        sort($expectedKeys);
        abort_unless($providedKeys === $expectedKeys, 422, 'Financial watermark fields are invalid.');
        $data = $request->validate([
            'report_uuid' => ['required', 'uuid'],
            'restaurant_uuid' => ['required', 'uuid'],
            'branch_uuid' => ['required', 'uuid'],
            'last_sequence' => ['required', 'integer', 'min:0', 'max:1000000000000'],
        ]);

        $duplicate = DB::transaction(function () use ($data, $device, $token): bool {
            $lockedDevice = DB::table('sync_devices')->where('id', $device->id)->lockForUpdate()->first();
            abort_unless($lockedDevice && $lockedDevice->status === 'active'
                && $lockedDevice->installation_uuid === $device->installation_uuid
                && hash_equals((string) $lockedDevice->token_hash, hash('sha256', $token)), 401,
                'Invalid sync credentials.');
            $restaurant = DB::table('restaurants')->where('id', $lockedDevice->restaurant_id)
                ->where('active', true)->where('sync_uuid', $data['restaurant_uuid'])->first();
            $branch = DB::table('restaurant_branches')->where('id', $lockedDevice->branch_id)
                ->where('restaurant_id', $lockedDevice->restaurant_id)->where('active', true)
                ->where('sync_uuid', $data['branch_uuid'])->lockForUpdate()->first();
            abort_unless($restaurant && $branch, 403, 'Financial watermark scope is not authorized.');

            $watermark = DB::table('sync_financial_branch_watermarks')->where('branch_id', $branch->id)
                ->lockForUpdate()->first();
            if ($watermark) {
                abort_unless((int) $watermark->restaurant_id === (int) $restaurant->id, 403,
                    'Financial watermark scope is not authorized.');
                abort_unless((int) $data['last_sequence'] >= (int) $watermark->reported_sequence, 409,
                    'A stale financial watermark cannot replace a newer report.');
                if ($watermark->report_uuid === $data['report_uuid']) {
                    abort_unless((int) $watermark->reported_sequence === (int) $data['last_sequence'], 409,
                        'Financial watermark identity conflicts with a prior report.');
                    DB::table('sync_financial_branch_watermarks')->where('id', $watermark->id)->update([
                        'installation_uuid' => $lockedDevice->installation_uuid,
                        'reported_at' => now(), 'received_at' => now(), 'updated_at' => now(),
                    ]);
                    return true;
                }

                DB::table('sync_financial_branch_watermarks')->where('id', $watermark->id)->update([
                    'installation_uuid' => $lockedDevice->installation_uuid,
                    'report_uuid' => $data['report_uuid'], 'reported_sequence' => $data['last_sequence'],
                    'reported_at' => now(), 'received_at' => now(), 'updated_at' => now(),
                ]);
            } else {
                DB::table('sync_financial_branch_watermarks')->insert([
                    'restaurant_id' => $restaurant->id, 'branch_id' => $branch->id,
                    'installation_uuid' => $lockedDevice->installation_uuid,
                    'report_uuid' => $data['report_uuid'], 'reported_sequence' => $data['last_sequence'],
                    'reported_at' => now(), 'received_at' => now(), 'created_at' => now(), 'updated_at' => now(),
                ]);
            }

            DB::table('sync_devices')->where('id', $lockedDevice->id)->update([
                'last_seen_at' => now(), 'updated_at' => now(),
            ]);

            return false;
        });

        $receivedThrough = (int) DB::table('sync_financial_event_ledger')
            ->where('restaurant_id', $device->restaurant_id)->where('branch_id', $device->branch_id)
            ->max('branch_sequence');

        return response()->json([
            'report_uuid' => $data['report_uuid'], 'branch_uuid' => $data['branch_uuid'],
            'last_sequence' => (int) $data['last_sequence'], 'received_through' => $receivedThrough,
            'receipt' => $duplicate ? 'duplicate' : 'durably_recorded',
        ], $duplicate ? 200 : 202);
    }

    /** @param array<string, mixed> $payload @param array<string, mixed> $envelope */
    private function validatePayload(array $payload, array $envelope): void
    {
        abort_unless($payload['event_uuid'] === $envelope['event_uuid']
            && $payload['idempotency_key'] === $envelope['idempotency_key']
            && (int) $payload['source_audit_event_id'] === (int) $envelope['source_audit_event_id']
            && (int) $payload['branch_sequence'] === (int) $envelope['branch_sequence'], 409,
            'Financial event envelope and payload identities differ.');
        abort_unless(in_array($payload['financial_type'], ['payment_recorded', 'cash_movement'], true)
            && is_int($payload['source_subject_id']) && $payload['source_subject_id'] > 0
            && is_int($payload['source_actor_id']) && $payload['source_actor_id'] > 0
            && (is_null($payload['source_approver_id'])
                || (is_int($payload['source_approver_id']) && $payload['source_approver_id'] > 0))
            && is_int($payload['amount_millimes']) && $payload['amount_millimes'] > 0
            && $payload['amount_millimes'] <= 100000000 && $payload['currency'] === 'TND', 422,
            'Financial sync payload values are invalid.');
        $occurredAt = $payload['occurred_at'];
        $parsedAt = is_string($occurredAt)
            && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $occurredAt) === 1
            ? \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $occurredAt)
            : false;
        $dateErrors = \DateTimeImmutable::getLastErrors();
        abort_unless($parsedAt !== false && ($dateErrors === false
            || ($dateErrors['warning_count'] === 0 && $dateErrors['error_count'] === 0)), 422,
            'Financial event timestamp is invalid.');

        $sourceDrawer = $payload['source_drawer_id'];
        $targetDrawer = $payload['target_drawer_id'];
        abort_unless(($sourceDrawer === null || (is_int($sourceDrawer) && $sourceDrawer > 0))
            && ($targetDrawer === null || (is_int($targetDrawer) && $targetDrawer > 0)), 422,
            'Financial drawer reference is invalid.');

        if ($payload['financial_type'] === 'payment_recorded') {
            abort_unless(in_array($payload['payment_method'], ['cash', 'card_terminal'], true)
                && $payload['movement_kind'] === null && $payload['category'] === null
                && $targetDrawer === null
                && (($payload['payment_method'] === 'cash' && $sourceDrawer !== null)
                    || ($payload['payment_method'] === 'card_terminal' && $sourceDrawer === null)), 422,
                'Financial payment event is invalid.');

            return;
        }

        abort_unless($payload['payment_method'] === null
            && in_array($payload['movement_kind'], ['deposit', 'expense', 'withdrawal', 'transfer'], true)
            && ($payload['category'] === null || in_array($payload['category'],
                ['supplies', 'maintenance', 'utilities', 'other'], true)), 422,
            'Financial cash movement is invalid.');
        $validDrawers = match ($payload['movement_kind']) {
            'deposit' => $sourceDrawer === null && $targetDrawer !== null,
            'expense', 'withdrawal' => $sourceDrawer !== null && $targetDrawer === null,
            'transfer' => $sourceDrawer !== null && $targetDrawer !== null && $sourceDrawer !== $targetDrawer,
        };
        $validCategory = $payload['movement_kind'] === 'expense'
            ? $payload['category'] !== null : $payload['category'] === null;
        abort_unless($validDrawers && $validCategory, 422, 'Financial cash movement is invalid.');
    }
}
