<?php

namespace Modules\McpServer\Tests\Unit;

use Modules\McpServer\OAuth\PublicAddress;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PublicAddressTest extends TestCase
{
    #[DataProvider('publicAddresses')]
    public function testAcceptsPublicAddresses(string $ip): void
    {
        self::assertTrue(PublicAddress::isPublic($ip));
    }

    /** @return array<string, array{string}> */
    public static function publicAddresses(): array
    {
        return self::table([
            '1.1.1.1', '8.8.8.8', '93.184.216.34',
            // Neighbours of rejected ranges.
            '192.31.195.255', '192.31.197.0', '192.52.192.255', '192.52.194.0', '192.88.98.255', '192.88.100.0',
            '192.175.47.255', '192.175.49.0',
            '100.63.255.255', '100.128.0.0', '192.0.1.0', '192.0.3.0', '198.17.255.255', '198.20.0.0',
            '198.51.99.255', '198.51.101.0', '203.0.112.255', '203.0.114.0', '223.255.255.255',
            '2606:4700:4700::1111', '2001:4860:4860::8888', '2001:200::1', '2a00:1450:4001:80b::200e',
            // NAT64 and 6to4 wrapping a public IPv4 address (8.8.8.8).
            '64:ff9b::808:808', '2002:808:808::1',
            // IPv4-mapped and IPv4-compatible forms of a public IPv4 address.
            '::ffff:8.8.8.8', '::ffff:808:808', '::8.8.8.8',
        ]);
    }

    #[DataProvider('nonPublicAddresses')]
    public function testRejectsNonPublicAddresses(string $ip): void
    {
        self::assertFalse(PublicAddress::isPublic($ip));
    }

    /** @return array<string, array{string}> */
    public static function nonPublicAddresses(): array
    {
        return self::table([
            // IANA special-purpose anycast blocks.
            '192.31.196.0', '192.31.196.255', '192.52.193.1', '192.88.99.1', '192.175.48.1',
            // Not an address.
            '', 'localhost', '127.1', '2130706433', '[::1]', '1.1.1.1 ', 'fe80::1%eth0',
            // Private, loopback, link-local, unspecified.
            '0.0.0.0', '10.0.0.1', '127.0.0.1', '169.254.169.254', '172.16.0.1', '192.168.0.1',
            // Special-purpose IPv4, first and last address of each range.
            '100.64.0.0', '100.64.0.1', '100.127.255.255', '192.0.0.0', '192.0.0.255', '192.0.2.0', '192.0.2.255',
            '198.18.0.0', '198.18.0.1', '198.19.255.255', '198.51.100.0', '198.51.100.255',
            '203.0.113.0', '203.0.113.255', '224.0.0.0', '224.0.0.1', '239.255.255.255',
            '240.0.0.0', '255.255.255.255',
            // IPv6 unspecified, loopback, unique-local, link-local, site-local.
            '::', '::1', 'fc00::1', 'fd00::1', 'fe80::1', 'fec0::1',
            // Multicast, documentation, protocol assignments including Teredo, discard.
            'ff00::', 'ff02::1', 'ffff:ffff:ffff:ffff:ffff:ffff:ffff:ffff',
            '2001:db8::1', '2001:db8:ffff:ffff:ffff:ffff:ffff:ffff', '3fff::1', '3fff:fff:ffff::1',
            '2001::', '2001::1', '2001:0:ffff::1', '2001:1ff:ffff::1', '100::', '100::1',
            // Outside global unicast.
            '1fff::1', '4000::1',
            // IPv4-mapped.
            '::ffff:127.0.0.1', '::ffff:7f00:1', '::ffff:10.0.0.1', '::ffff:169.254.169.254', '::ffff:100.64.0.1',
            '::ffff:198.18.0.1', '::ffff:224.0.0.1', '0:0:0:0:0:ffff:127.0.0.1',
            // IPv4-compatible and IPv4-translated.
            '::127.0.0.1', '::10.0.0.1', '::169.254.169.254', '::ffff:0:127.0.0.1',
            // NAT64, well-known and local-use prefixes.
            '64:ff9b::7f00:1', '64:ff9b::10.0.0.1', '64:ff9b::169.254.169.254', '64:ff9b::100.64.0.1',
            '64:ff9b:1::7f00:1', '64:ff9b:1::10.0.0.1', '64:ff9b:1:a00:0:100::', '64:ff9b:1::8.8.8.8',
            // 6to4.
            '2002:7f00:1::', '2002:7f00:1::1', '2002:a00:1::1', '2002:a9fe:a9fe::1', '2002:6440:1::1', '2002:c612:1::1',
        ]);
    }

    /**
     * @param string[] $addresses
     *
     * @return array<string, array{string}>
     */
    private static function table(array $addresses): array
    {
        $table = [];
        foreach ($addresses as $address) {
            $table['"'.$address.'"'] = [$address];
        }

        return $table;
    }
}
