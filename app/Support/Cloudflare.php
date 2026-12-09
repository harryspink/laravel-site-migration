<?php

namespace App\Support;

/**
 * Recognises Cloudflare's addresses, to tell a site that sits behind
 * Cloudflare from one whose name points straight at a server.
 *
 * The ranges are the ones Cloudflare publishes at cloudflare.com/ips
 * (read in December 2026). They change rarely; a range missing here only
 * means such a site is described as behind "a proxy" instead of by name.
 */
final class Cloudflare
{
    private const RANGES = [
        '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18',
        '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17',
        '162.158.0.0/15', '104.16.0.0/13', '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
        '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32',
        '2a06:98c0::/29', '2c0f:f248::/32',
    ];

    public static function owns(string $ip): bool
    {
        $address = @inet_pton($ip);

        if ($address === false) {
            return false;
        }

        foreach (self::RANGES as $range) {
            [$network, $bits] = explode('/', $range);
            $network = inet_pton($network);
            $bits = (int) $bits;

            // An IPv4 address is never inside an IPv6 range, or the other way round.
            if (strlen($network) !== strlen($address)) {
                continue;
            }

            $whole = intdiv($bits, 8);
            $rest = $bits % 8;

            if (substr($address, 0, $whole) !== substr($network, 0, $whole)) {
                continue;
            }

            if ($rest === 0) {
                return true;
            }

            $mask = (0xFF << (8 - $rest)) & 0xFF;

            if ((ord($address[$whole]) & $mask) === (ord($network[$whole]) & $mask)) {
                return true;
            }
        }

        return false;
    }
}
