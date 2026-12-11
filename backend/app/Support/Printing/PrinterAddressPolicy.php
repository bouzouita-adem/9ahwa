<?php

namespace App\Support\Printing;

final class PrinterAddressPolicy
{
    /**
     * Accept only literal IPv4 addresses inside an administrator-configured CIDR.
     * DNS names, loopback, link-local, public addresses, and network discovery are excluded.
     *
     * @param array<int, string> $allowedCidrs
     */
    public static function isAllowed(string $address, array $allowedCidrs): bool
    {
        $ip = filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4);
        if (! is_string($ip) || $allowedCidrs === []) {
            return false;
        }

        $packedIp = ip2long($ip);
        if ($packedIp === false) {
            return false;
        }
        $ipUnsigned = (float) sprintf('%u', $packedIp);
        $privateRanges = [['10.0.0.0', 8], ['172.16.0.0', 12], ['192.168.0.0', 16]];
        $insidePrivateRange = false;
        foreach ($privateRanges as [$privateNetwork, $privatePrefix]) {
            $privateMask = (0xffffffff << (32 - $privatePrefix)) & 0xffffffff;
            $privateNetworkUnsigned = (float) sprintf('%u', ip2long($privateNetwork));
            if (((int) $ipUnsigned & $privateMask) === ((int) $privateNetworkUnsigned & $privateMask)) {
                $insidePrivateRange = true;
                break;
            }
        }
        if (! $insidePrivateRange) {
            return false;
        }

        foreach ($allowedCidrs as $cidr) {
            if (! is_string($cidr) || preg_match('/^(\d{1,3}(?:\.\d{1,3}){3})\/(\d{1,2})$/', $cidr, $matches) !== 1) {
                continue;
            }
            $network = filter_var($matches[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4);
            $prefix = (int) $matches[2];
            if (! is_string($network) || $prefix < 8 || $prefix > 32) {
                continue;
            }
            $networkPacked = ip2long($network);
            if ($networkPacked === false) {
                continue;
            }
            $mask = $prefix === 0 ? 0 : (0xffffffff << (32 - $prefix)) & 0xffffffff;
            $networkUnsigned = (float) sprintf('%u', $networkPacked);
            if (((int) $ipUnsigned & $mask) === ((int) $networkUnsigned & $mask)) {
                return true;
            }
        }

        return false;
    }
}
