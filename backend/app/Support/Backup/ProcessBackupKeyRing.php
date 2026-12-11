<?php

namespace App\Support\Backup;

use RuntimeException;

/**
 * Reads keys injected into the PHP process by an external secret manager.
 * It intentionally does not read Laravel's .env/config repository.
 */
final class ProcessBackupKeyRing implements BackupKeyProvider
{
    public function activeKey(): array
    {
        $id = getenv('RESTOFLOW_BACKUP_ACTIVE_KEY_ID');
        if (! is_string($id) || ! preg_match('/^[A-Za-z0-9._-]{1,64}$/', $id)) {
            throw new RuntimeException('An external backup key provider is not configured.');
        }

        return ['id' => $id, 'key' => $this->key($id)];
    }

    public function key(string $id): string
    {
        $json = getenv('RESTOFLOW_BACKUP_KEYRING');
        if (! is_string($json) || $json === '') {
            throw new RuntimeException('An external backup key provider is not configured.');
        }

        try {
            $keyRing = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new RuntimeException('The external backup key provider returned invalid data.');
        }

        if (! is_array($keyRing) || ! isset($keyRing[$id]) || ! is_string($keyRing[$id])) {
            throw new RuntimeException('The requested backup key version is unavailable.');
        }

        $key = base64_decode($keyRing[$id], true);
        if (! is_string($key) || strlen($key) !== 32) {
            throw new RuntimeException('The requested backup key version is invalid.');
        }

        return $key;
    }

    public function recoveryPublicKey(): array
    {
        $id = getenv('RESTOFLOW_BACKUP_RECOVERY_KEY_ID');
        $encodedKey = getenv('RESTOFLOW_BACKUP_RECOVERY_PUBLIC_KEY');
        if (! is_string($id) || ! preg_match('/^[A-Za-z0-9._-]{1,64}$/', $id)
            || ! is_string($encodedKey) || $encodedKey === '' || ! function_exists('sodium_crypto_box_seal')) {
            throw new RuntimeException('An external backup recovery public key is not configured.');
        }

        $key = base64_decode($encodedKey, true);
        if (! is_string($key) || strlen($key) !== SODIUM_CRYPTO_BOX_PUBLICKEYBYTES) {
            throw new RuntimeException('The external backup recovery public key is invalid.');
        }

        return ['id' => $id, 'key' => $key];
    }
}
