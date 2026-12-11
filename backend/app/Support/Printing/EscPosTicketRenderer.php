<?php

namespace App\Support\Printing;

final class EscPosTicketRenderer
{
    /**
     * Render the current immutable ticket snapshot for the explicitly selected ESC/POS CP858 profile.
     * Arabic and other characters not representable in CP858 fail closed instead of being garbled.
     */
    public function render(array $payload, string $operationKey): string
    {
        if (strlen($operationKey) !== 64 || ! ctype_xdigit($operationKey)
            || ! in_array($payload['ticket_type'] ?? null, ['preparation', 'modification', 'cancellation', 'receipt', 'test'], true)
            || ! is_array($payload['lines'] ?? null)) {
            throw new PrinterConfigurationFailure('PRINT_TICKET_INVALID');
        }

        $rows = [
            'RESTOFLOW',
            strtoupper((string) $payload['ticket_type']),
            $this->safeLine((string) ($payload['location'] ?? '')),
            '------------------------------------------',
        ];
        foreach ($payload['lines'] as $line) {
            if (! is_array($line) || ! is_array($line['options'] ?? [])) {
                throw new PrinterConfigurationFailure('PRINT_TICKET_INVALID');
            }
            $rows[] = max(0, (int) ($line['quantity'] ?? 0)).' x '.$this->safeLine((string) ($line['name'] ?? ''));
            foreach ($line['options'] ?? [] as $option) {
                if (! is_array($option)) {
                    throw new PrinterConfigurationFailure('PRINT_TICKET_INVALID');
                }
                $rows[] = '  '.$this->safeLine((string) ($option['group_name'] ?? '')).' '
                    .$this->safeLine((string) ($option['name'] ?? ''));
            }
        }
        $changes = $payload['change']['items'] ?? [];
        if (! is_array($changes)) {
            throw new PrinterConfigurationFailure('PRINT_TICKET_INVALID');
        }
        foreach ($changes as $change) {
            if (! is_array($change)) {
                throw new PrinterConfigurationFailure('PRINT_TICKET_INVALID');
            }
            $rows[] = $this->safeLine((string) ($change['name'] ?? '')).' '
                .(int) ($change['previous_quantity'] ?? 0).' -> '.(int) ($change['quantity'] ?? 0);
        }
        if (isset($payload['amount_millimes'])) {
            $amount = (int) $payload['amount_millimes'];
            if ($amount < 0) {
            throw new PrinterConfigurationFailure('PRINT_TICKET_INVALID');
            }
            $rows[] = 'TOTAL '.intdiv($amount, 1000).'.'.str_pad((string) ($amount % 1000), 3, '0', STR_PAD_LEFT);
            $paymentMethod = $payload['payment_method'] ?? null;
            if (! in_array($paymentMethod, ['cash', 'card_terminal'], true)) {
                throw new PrinterConfigurationFailure('PRINT_TICKET_INVALID');
            }
            $rows[] = 'PAYMENT '.$paymentMethod;
        }
        $rows[] = '';

        $text = strtr(implode("\n", $rows), [
            '’' => "'", '‘' => "'", '“' => '"', '”' => '"', '–' => '-', '—' => '-', '…' => '...',
        ]);
        $encoded = function_exists('iconv') ? @iconv('UTF-8', 'CP858', $text) : false;
        if (! is_string($encoded) || str_contains($encoded, "\0")) {
            throw new PrinterConfigurationFailure('PRINT_ENCODING_UNSUPPORTED');
        }
        if (strlen($encoded) > 8192) {
            throw new PrinterConfigurationFailure('PRINT_TICKET_INVALID');
        }

        // ESC @ initializes; ESC t 19 selects CP858 on the explicitly configured profile;
        // GS V 0 cuts only after the complete ticket bytes have been accepted by TCP.
        return "\x1B@\x1Bt\x13".$encoded."\n\x1D\x56\x00";
    }

    private function safeLine(string $value): string
    {
        $value = strtr($value, [
            '’' => "'", '‘' => "'", '“' => '"', '”' => '"', '–' => '-', '—' => '-', '…' => '...',
        ]);
        $clean = preg_replace('/[\x00-\x1F\x7F]/u', ' ', $value);
        if (! is_string($clean)) {
            throw new PrinterConfigurationFailure('PRINT_ENCODING_UNSUPPORTED');
        }

        return $clean;
    }
}
