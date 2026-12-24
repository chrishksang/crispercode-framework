<?php

declare(strict_types=1);

namespace Tests\CrisperCode\Utils;

use CrisperCode\Utils\IpRange;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tests for IpRange.
 */
class IpRangeTest extends TestCase
{
    #[DataProvider('containsCases')]
    public function testContains(string $range, string $ip, bool $expected): void
    {
        $this->assertSame($expected, IpRange::fromString($range)->contains($ip));
    }

    /**
     * @return array<string, array{string, string, bool}>
     */
    public static function containsCases(): array
    {
        return [
            'IPv4 inside' => ['172.16.0.0/12', '172.31.255.255', true],
            'IPv4 just outside' => ['172.16.0.0/12', '172.32.0.0', false],
            'IPv4 bare address matches itself' => ['192.0.2.1', '192.0.2.1', true],
            'IPv4 bare address matches nothing else' => ['192.0.2.1', '192.0.2.2', false],
            'IPv4 /32' => ['192.0.2.1/32', '192.0.2.1', true],
            'IPv4 /0 matches every IPv4 address' => ['0.0.0.0/0', '203.0.113.9', true],
            'IPv4 /0 does not match IPv6' => ['0.0.0.0/0', '2001:db8::1', false],
            'IPv4 host bits in the range are ignored' => ['10.1.2.3/8', '10.9.9.9', true],
            'IPv4 range matches an IPv4-mapped address' => ['10.0.0.0/8', '::ffff:10.1.2.3', true],
            'IPv6 inside' => ['2400:cb00::/32', '2400:cb00:ffff::1', true],
            'IPv6 outside' => ['2400:cb00::/32', '2400:cb01::1', false],
            'IPv6 bare address' => ['2001:db8::1', '2001:0db8:0:0:0:0:0:1', true],
            'IPv6 /128 excludes a neighbour' => ['2001:db8::1/128', '2001:db8::2', false],
            'IPv6 prefix inside a byte: inside' => ['2001:db8::/33', '2001:db8:7fff::1', true],
            'IPv6 prefix inside a byte: outside' => ['2001:db8::/33', '2001:db8:8000::1', false],
            'IPv6 /0 matches every IPv6 address' => ['::/0', '2001:db8::1', true],
            'IPv6 /0 does not match IPv4' => ['::/0', '203.0.113.9', false],
            'IPv4-mapped range is an IPv4 range' => ['::ffff:10.0.0.0/104', '10.1.2.3', true],
            'IPv4-mapped range excludes other IPv4' => ['::ffff:10.0.0.0/104', '11.0.0.1', false],
            'not an address' => ['10.0.0.0/8', 'garbage', false],
            'empty string' => ['10.0.0.0/8', '', false],
        ];
    }

    #[DataProvider('malformedRanges')]
    public function testFromStringRejectsMalformedRange(string $range): void
    {
        $this->expectException(\InvalidArgumentException::class);

        IpRange::fromString($range);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function malformedRanges(): array
    {
        return [
            'empty' => [''],
            'not an address' => ['proxy.internal'],
            'incomplete IPv4' => ['10.0.0/8'],
            'IPv4 prefix too long' => ['10.0.0.0/33'],
            'IPv6 prefix too long' => ['2001:db8::/129'],
            'missing prefix' => ['10.0.0.0/'],
            'negative prefix' => ['10.0.0.0/-1'],
            'non-numeric prefix' => ['10.0.0.0/eight'],
            'netmask instead of prefix' => ['10.0.0.0/255.0.0.0'],
            'prefix with a leading zero' => ['10.0.0.0/08'],
            'IPv6 prefix with a leading zero' => ['2001:db8::/032'],
            'two slashes' => ['10.0.0.0/8/8'],
            'surrounding whitespace' => [' 10.0.0.0/8'],
            'IPv4-mapped range wider than IPv4' => ['::ffff:10.0.0.0/8'],
        ];
    }

    public function testStringFormIsCanonical(): void
    {
        $this->assertSame('10.0.0.0/8', (string) IpRange::fromString('10.1.2.3/8'));
        $this->assertSame('192.0.2.1/32', (string) IpRange::fromString('192.0.2.1'));
        $this->assertSame('2001:db8::/32', (string) IpRange::fromString('2001:0DB8:0:1::/32'));
        $this->assertSame('10.0.0.0/8', (string) IpRange::fromString('::ffff:10.0.0.0/104'));
    }
}
