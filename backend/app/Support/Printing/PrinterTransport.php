<?php

namespace App\Support\Printing;

interface PrinterTransport
{
    /** @throws PrintDeliveryUnknown when a write began but completion is uncertain. */
    public function send(string $address, int $port, string $bytes): void;
}
