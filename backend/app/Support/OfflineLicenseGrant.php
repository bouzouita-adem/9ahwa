<?php

namespace App\Support;

use App\Exceptions\LicenseSigningUnavailable;
use Illuminate\Support\Str;
use Throwable;

/** Signs short-lived offline entitlements on cloud installations and verifies them on branches. */
final class OfflineLicenseGrant
{
    private const FEATURES = [
        'multi_branch', 'thermal_printing', 'advanced_reporting', 'offline_sync',
        'reservations', 'loyalty', 'central_catalog', 'group_reporting',
    ];

    /** @param array<string, mixed> $claims */
    public function issue(array $claims): string
    {
        return $this->issueWithMetadata($claims)['token'];
    }

    /** @param array<string, mixed> $claims
     *  @return array{token: string, key_id: string, fingerprint: string}
     */
    public function issueWithMetadata(array $claims): array
    {
        if (config('pack08.installation_role') !== 'cloud') {
            throw new LicenseSigningUnavailable('License grants may only be issued by a cloud installation.');
        }

        $key = $this->loadActiveSigningKey();
        $keyId = $key['key_id'];
        $issuer = (string) config('saas.license.issuer_id', '');
        if (! Str::isUuid($issuer)) {
            throw new LicenseSigningUnavailable('Cloud license signing is not configured.');
        }

        $header = ['alg' => 'RS256', 'typ' => 'RFLG', 'kid' => $keyId];
        $payload = $this->validatedClaims($claims, $issuer);
        $encodedHeader = $this->encodeJson($header);
        $encodedPayload = $this->encodeJson($payload);
        $message = $encodedHeader.'.'.$encodedPayload;
        $signature = '';
        if (! openssl_sign($message, $signature, $key['private_key'], OPENSSL_ALGO_SHA256)) {
            throw new LicenseSigningUnavailable('Cloud license grant signing failed.');
        }

        return ['token' => $message.'.'.$this->base64UrlEncode($signature),
            'key_id' => $key['key_id'], 'fingerprint' => $key['fingerprint']];
    }

    /** @param array<string, string> $expectedScope
     *  @return array<string, mixed>|null
     */
    public function verify(string $token, array $expectedScope = []): ?array
    {
        try {
            if (strlen($token) > 32768) {
                return null;
            }
            $parts = explode('.', $token);
            if (count($parts) !== 3) {
                return null;
            }
            [$encodedHeader, $encodedPayload, $encodedSignature] = $parts;
            $header = json_decode($this->base64UrlDecode($encodedHeader), true, 16, JSON_THROW_ON_ERROR);
            $claims = json_decode($this->base64UrlDecode($encodedPayload), true, 32, JSON_THROW_ON_ERROR);
            $signature = $this->base64UrlDecode($encodedSignature);
            if (! is_array($header) || array_keys($header) !== ['alg', 'typ', 'kid']
                || $header['alg'] !== 'RS256' || $header['typ'] !== 'RFLG'
                || ! is_string($header['kid']) || ! is_array($claims)) {
                return null;
            }

            $keys = config('saas.license.verification_keys', []);
            $publicKeyPath = is_array($keys) ? ($keys[$header['kid']] ?? null) : null;
            if (! is_string($publicKeyPath) || $publicKeyPath === ''
                || ! is_file($publicKeyPath) || ! is_readable($publicKeyPath)) {
                return null;
            }
            $publicKeyContents = file_get_contents($publicKeyPath);
            $publicKey = is_string($publicKeyContents) ? openssl_pkey_get_public($publicKeyContents) : false;
            unset($publicKeyContents);
            $publicDetails = $publicKey === false ? false : openssl_pkey_get_details($publicKey);
            if (! is_array($publicDetails) || ($publicDetails['type'] ?? null) !== OPENSSL_KEYTYPE_RSA
                || (int) ($publicDetails['bits'] ?? 0) < 2048) {
                return null;
            }
            if ($publicKey === false || openssl_verify(
                $encodedHeader.'.'.$encodedPayload,
                $signature,
                $publicKey,
                OPENSSL_ALGO_SHA256,
            ) !== 1) {
                return null;
            }

            $validated = $this->validatedClaims($claims, (string) config('saas.license.issuer_id', ''));
            $now = now()->timestamp;
            $skew = max(0, min(600, (int) config('saas.license.clock_skew_seconds', 120)));
            $maxLifetime = max(1, min(30, (int) config('saas.license.max_grant_days', 7))) * 86400;
            if ($validated['iat'] > $now + $skew || $validated['nbf'] > $now + $skew
                || $validated['exp'] <= $now - $skew || $validated['exp'] <= $validated['iat']
                || $validated['nbf'] > $validated['exp']
                || $validated['exp'] - $validated['iat'] > $maxLifetime + $skew) {
                return null;
            }

            foreach ($expectedScope as $claim => $expectedValue) {
                if (! isset($validated[$claim]) || ! is_string($validated[$claim])
                    || ! hash_equals($expectedValue, $validated[$claim])) {
                    return null;
                }
            }

            return $validated;
        } catch (Throwable) {
            return null;
        }
    }

    /** @param array<string, mixed> $claims
     *  @return array<string, mixed>
     */
    private function validatedClaims(array $claims, string $issuer): array
    {
        $required = [
            'iss', 'aud', 'jti', 'restaurant_uuid', 'branch_uuid', 'installation_uuid',
            'device_uuid', 'plan_slug', 'features', 'iat', 'nbf', 'exp',
        ];
        if (array_diff($required, array_keys($claims)) !== [] || array_diff(array_keys($claims), $required) !== []) {
            throw new \InvalidArgumentException('License grant claim set is invalid.');
        }
        foreach (['iss', 'aud', 'jti', 'restaurant_uuid', 'branch_uuid', 'installation_uuid', 'device_uuid', 'plan_slug'] as $key) {
            if (! is_string($claims[$key]) || $claims[$key] === '') {
                throw new \InvalidArgumentException('License grant claim is invalid.');
            }
        }
        foreach (['jti', 'restaurant_uuid', 'branch_uuid', 'installation_uuid', 'device_uuid'] as $key) {
            if (! Str::isUuid($claims[$key])) {
                throw new \InvalidArgumentException('License grant identity is invalid.');
            }
        }
        if (preg_match('/^[a-z0-9][a-z0-9_-]{0,39}$/', $claims['plan_slug']) !== 1) {
            throw new \InvalidArgumentException('License grant plan is invalid.');
        }
        if ($issuer === '' || ! hash_equals($issuer, $claims['iss'])
            || $claims['aud'] !== 'restoflow-branch' || ! is_array($claims['features'])) {
            throw new \InvalidArgumentException('License grant authority is invalid.');
        }
        if (array_diff(array_keys($claims['features']), self::FEATURES) !== []) {
            throw new \InvalidArgumentException('License grant feature set is invalid.');
        }
        foreach ($claims['features'] as $enabled) {
            if (! is_bool($enabled)) {
                throw new \InvalidArgumentException('License grant feature value is invalid.');
            }
        }
        foreach (['iat', 'nbf', 'exp'] as $key) {
            if (! is_int($claims[$key]) || $claims[$key] < 1) {
                throw new \InvalidArgumentException('License grant time claim is invalid.');
            }
        }

        return $claims;
    }

    /** @param array<string, mixed> $value */
    private function encodeJson(array $value): string
    {
        return $this->base64UrlEncode(json_encode(
            $value,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        ));
    }

    private function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private function base64UrlDecode(string $value): string
    {
        if ($value === '' || preg_match('/^[A-Za-z0-9_-]+$/', $value) !== 1) {
            throw new \InvalidArgumentException('License grant encoding is invalid.');
        }
        $decoded = base64_decode(strtr($value, '-_', '+/').str_repeat('=', (4 - strlen($value) % 4) % 4), true);
        if (! is_string($decoded)) {
            throw new \InvalidArgumentException('License grant encoding is invalid.');
        }
        if (! hash_equals($this->base64UrlEncode($decoded), $value)) {
            throw new \InvalidArgumentException('License grant encoding is not canonical.');
        }

        return $decoded;
    }

    /** @return array{key_id: string, fingerprint: string, private_key: \OpenSSLAsymmetricKey} */
    private function loadActiveSigningKey(): array
    {
        $keyId = (string) config('saas.license.active_key_id', '');
        $privateKeyPath = (string) config('saas.license.signing_private_key_path', '');
        $privateKeyContents = $privateKeyPath !== '' && is_file($privateKeyPath) && is_readable($privateKeyPath)
            ? file_get_contents($privateKeyPath) : false;
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,99}$/', $keyId) !== 1 || ! is_string($privateKeyContents)) {
            throw new LicenseSigningUnavailable('Cloud license signing is not configured.');
        }

        $privateKey = openssl_pkey_get_private($privateKeyContents);
        unset($privateKeyContents);
        $privateDetails = $privateKey === false ? false : openssl_pkey_get_details($privateKey);
        $verificationKeys = config('saas.license.verification_keys', []);
        $publicKeyPath = is_array($verificationKeys) ? ($verificationKeys[$keyId] ?? null) : null;
        $publicKeyContents = is_string($publicKeyPath) && $publicKeyPath !== ''
            && is_file($publicKeyPath) && is_readable($publicKeyPath) ? file_get_contents($publicKeyPath) : false;
        $publicKey = is_string($publicKeyContents) ? openssl_pkey_get_public($publicKeyContents) : false;
        unset($publicKeyContents);
        $publicDetails = $publicKey === false ? false : openssl_pkey_get_details($publicKey);
        if ($privateKey === false || ! is_array($privateDetails) || ! is_array($publicDetails)
            || ! is_string($privateDetails['key'] ?? null) || ! is_string($publicDetails['key'] ?? null)) {
            throw new LicenseSigningUnavailable('Cloud license signing key is unavailable.');
        }
        if (($privateDetails['type'] ?? null) !== OPENSSL_KEYTYPE_RSA
            || ($publicDetails['type'] ?? null) !== OPENSSL_KEYTYPE_RSA
            || (int) ($privateDetails['bits'] ?? 0) < 2048 || (int) ($publicDetails['bits'] ?? 0) < 2048) {
            throw new LicenseSigningUnavailable('Cloud license keys do not meet the minimum RSA strength.');
        }

        $privateFingerprint = hash('sha256', preg_replace('/\s+/', '', $privateDetails['key']));
        $publicFingerprint = hash('sha256', preg_replace('/\s+/', '', $publicDetails['key']));
        if (! hash_equals($publicFingerprint, $privateFingerprint)) {
            throw new LicenseSigningUnavailable('Cloud signing and verification keys do not match.');
        }

        return ['key_id' => $keyId, 'fingerprint' => $privateFingerprint, 'private_key' => $privateKey];
    }
}
