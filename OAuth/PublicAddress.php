<?php

namespace Modules\McpServer\OAuth;

/**
 * Decides whether an IP address is safe to contact on behalf of a remote client.
 *
 * FILTER_FLAG_NO_PRIV_RANGE and FILTER_FLAG_NO_RES_RANGE miss several non-public
 * ranges and do not look inside IPv6 addresses that carry an IPv4 address.
 */
final class PublicAddress
{
    /** Non-public IPv4 ranges that filter_var() does not reliably reject. */
    private const REJECTED_IPV4 = [
        ['100.64.0.0', 10],   // Carrier-grade NAT
        ['192.0.0.0', 24],    // IETF protocol assignments
        ['192.0.2.0', 24],    // Documentation
        ['192.31.196.0', 24], // AS112 anycast
        ['192.52.193.0', 24], // AMT anycast
        ['192.88.99.0', 24],  // Deprecated 6to4 relay anycast
        ['192.175.48.0', 24], // AS112 anycast
        ['198.18.0.0', 15],   // Benchmarking
        ['198.51.100.0', 24], // Documentation
        ['203.0.113.0', 24],  // Documentation
        ['224.0.0.0', 4],     // Multicast
        ['240.0.0.0', 4],     // Reserved and broadcast
    ];

    /** Non-public ranges inside the IPv6 global unicast block. */
    private const REJECTED_IPV6 = [
        ['2001::', 23],     // IETF protocol assignments, including Teredo 2001::/32
        ['2001:db8::', 32], // Documentation
        ['3fff::', 20],     // Documentation
    ];

    /** IPv6 prefixes that embed an IPv4 address, with the byte offset of that address. */
    private const EMBEDDED_IPV4 = [
        ['::ffff:0:0', 96, 12], // IPv4-mapped
        ['::', 96, 12],         // IPv4-compatible
        ['64:ff9b::', 96, 12],  // NAT64
        ['2002::', 16, 2],      // 6to4
    ];

    public static function isPublic(string $ip): bool
    {
        if (false === filter_var($ip, FILTER_VALIDATE_IP)) {
            return false;
        }
        $bytes = inet_pton($ip);
        if (false === $bytes) {
            return false;
        }
        if (4 === strlen($bytes)) {
            return false !== filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)
                && !self::inAny($bytes, self::REJECTED_IPV4);
        }

        // The private and reserved flags are applied to IPv4 only. For IPv6 the rules below
        // are complete on their own, and an address that embeds an IPv4 address must reach
        // them whatever a given PHP version's flags make of the IPv6 form.

        foreach (self::EMBEDDED_IPV4 as [$network, $prefix, $offset]) {
            if (self::inRange($bytes, $network, $prefix)) {
                return self::isPublic((string) inet_ntop(substr($bytes, $offset, 4)));
            }
        }

        // Only 2000::/3 is allocated as global unicast. Everything else, such as
        // multicast ff00::/8, discard 100::/64 and local-use NAT64 64:ff9b:1::/48, is
        // refused. Local-use NAT64 is not unwrapped because the position of its IPv4
        // address depends on a prefix length only the local network knows.
        return self::inRange($bytes, '2000::', 3) && !self::inAny($bytes, self::REJECTED_IPV6);
    }

    /** @param array<int, array{string, int}> $ranges */
    private static function inAny(string $bytes, array $ranges): bool
    {
        foreach ($ranges as [$network, $prefix]) {
            if (self::inRange($bytes, $network, $prefix)) {
                return true;
            }
        }

        return false;
    }

    private static function inRange(string $bytes, string $network, int $prefix): bool
    {
        $networkBytes = (string) inet_pton($network);
        $whole = intdiv($prefix, 8);
        if (substr($bytes, 0, $whole) !== substr($networkBytes, 0, $whole)) {
            return false;
        }
        $remaining = $prefix % 8;
        if (0 === $remaining) {
            return true;
        }
        $mask = (0xFF << (8 - $remaining)) & 0xFF;

        return (ord($bytes[$whole]) & $mask) === (ord($networkBytes[$whole]) & $mask);
    }
}
