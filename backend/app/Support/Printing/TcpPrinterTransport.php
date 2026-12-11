<?php

namespace App\Support\Printing;

use RuntimeException;

final class TcpPrinterTransport implements PrinterTransport
{
    public function send(string $address, int $port, string $bytes): void
    {
        $timeout = (float) config('printing.connect_timeout_seconds', 2);
        $socket = @stream_socket_client('tcp://'.$address.':'.$port, $errorCode, $errorMessage, $timeout,
            STREAM_CLIENT_CONNECT);
        if (! is_resource($socket)) {
            throw new RuntimeException('PRINT_CONNECT_FAILED');
        }

        stream_set_timeout($socket, (int) ceil($timeout));
        try {
            $offset = 0;
            $length = strlen($bytes);
            while ($offset < $length) {
                $written = @fwrite($socket, substr($bytes, $offset));
                if (! is_int($written) || $written < 1) {
                    throw new PrintDeliveryUnknown('PRINT_DELIVERY_UNKNOWN');
                }
                $offset += $written;
            }
            if (! @fflush($socket)) {
                throw new PrintDeliveryUnknown('PRINT_DELIVERY_UNKNOWN');
            }
        } catch (PrintDeliveryUnknown $exception) {
            throw $exception;
        } catch (\Throwable) {
            throw new PrintDeliveryUnknown('PRINT_DELIVERY_UNKNOWN');
        } finally {
            fclose($socket);
        }
    }
}
