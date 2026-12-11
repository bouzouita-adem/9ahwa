<?php

namespace App\Support;

use App\Contracts\PrinterAdapter;
use App\Support\Printing\EscPosTicketRenderer;
use App\Support\Printing\PrinterAddressPolicy;
use App\Support\Printing\PrinterOutputDisabled;
use App\Support\Printing\PrinterConfigurationFailure;
use App\Support\Printing\PrinterTransport;
final class NetworkEscPosPrinterAdapter implements PrinterAdapter
{
    public function __construct(
        private readonly PrinterTransport $transport,
        private readonly EscPosTicketRenderer $renderer,
    ) {
    }

    public function print(object $printer, array $payload, string $operationKey): void
    {
        $allowlist = config('printing.network_cidrs', []);
        if (! config('printing.network_enabled') || ! is_array($allowlist) || $allowlist === []) {
            throw new PrinterOutputDisabled('PRINT_PHYSICAL_OUTPUT_DISABLED');
        }
        $address = is_string($printer->host ?? null) ? $printer->host : '';
        if (! PrinterAddressPolicy::isAllowed($address, $allowlist)) {
            throw new PrinterConfigurationFailure('PRINT_ADDRESS_NOT_ALLOWED');
        }
        if (($printer->adapter ?? null) !== 'network_escpos') {
            throw new PrinterConfigurationFailure('PRINT_ADAPTER_MISMATCH');
        }

        $this->transport->send($address, 9100, $this->renderer->render($payload, $operationKey));
    }
}
