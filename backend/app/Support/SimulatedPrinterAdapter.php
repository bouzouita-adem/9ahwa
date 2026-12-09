<?php

namespace App\Support;

use App\Contracts\PrinterAdapter;
use RuntimeException;

final class SimulatedPrinterAdapter implements PrinterAdapter
{
    public function print(object $printer, array $payload, string $operationKey): void
    {
        if ($printer->adapter !== 'simulated' || !isset($payload['ticket_type'], $payload['lines'])
            || !is_array($payload['lines']) || strlen($operationKey) !== 64) {
            throw new RuntimeException('SIMULATED_PRINTER_REJECTED_TICKET');
        }
    }
}
