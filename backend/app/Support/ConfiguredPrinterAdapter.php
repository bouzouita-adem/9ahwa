<?php

namespace App\Support;

use App\Contracts\PrinterAdapter;
use App\Support\Printing\PrinterConfigurationFailure;

final class ConfiguredPrinterAdapter implements PrinterAdapter
{
    public function __construct(
        private readonly SimulatedPrinterAdapter $simulated,
        private readonly NetworkEscPosPrinterAdapter $networkEscPos,
    ) {
    }

    public function print(object $printer, array $payload, string $operationKey): void
    {
        switch ($printer->adapter ?? null) {
            case 'simulated':
                $this->simulated->print($printer, $payload, $operationKey);
                return;
            case 'network_escpos':
                $this->networkEscPos->print($printer, $payload, $operationKey);
                return;
            default:
                throw new PrinterConfigurationFailure('PRINT_ADAPTER_UNSUPPORTED');
        }
    }
}
