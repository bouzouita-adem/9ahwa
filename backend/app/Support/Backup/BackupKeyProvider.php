<?php

namespace App\Support\Backup;

interface BackupKeyProvider
{
    /** @return array{id:string,key:string} Raw 32-byte key material. */
    public function activeKey(): array;

    /** Return a historical key by its non-secret identifier. */
    public function key(string $id): string;

    /** @return array{id:string,key:string} Public libsodium sealed-box key; private half stays offline. */
    public function recoveryPublicKey(): array;
}
