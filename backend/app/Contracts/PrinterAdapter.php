<?php

namespace App\Contracts;

interface PrinterAdapter
{
    /**
     * Accept one immutable ticket payload. Implementations must treat operationKey as an idempotency
     * key so a worker crash after physical output cannot print the same ticket twice. Throw on failure;
     * callers persist only a fixed error code, never exception text.
     */
    public function print(object $printer, array $payload, string $operationKey): void;
}
