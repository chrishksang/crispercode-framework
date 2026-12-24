<?php

declare(strict_types=1);

namespace CrisperCode\Utils;

/**
 * An IPv4 or IPv6 network in CIDR notation, or a single address.
 *
 * IPv4-mapped IPv6 (`::ffff:a.b.c.d`) is treated as IPv4 throughout, because a dual-stack
 * listener reports IPv4 peers in that form. An IPv4 range never contains an IPv6 address
 * and the reverse, so trusting every peer takes both `0.0.0.0/0` and `::/0`.
 *
 * @package CrisperCode\Utils
 */
final class IpRange implements \Stringable
{
    private const IPV4_MAPPED_PREFIX = "\0\0\0\0\0\0\0\0\0\0\xff\xff";

    /**
     * @param string $network Packed network address, host bits cleared.
     * @param int $prefixLength Number of leading bits an address must share with the network.
     */
    private function __construct(
        private readonly string $network,
        private readonly int $prefixLength
    ) {
    }

    /**
     * Parses `address` or `address/prefix`. Host bits set in the address are ignored.
     *
     * @throws \InvalidArgumentException If the address or the prefix length is malformed.
     */
    public static function fromString(string $range): self
    {
        $parts = explode('/', $range);
        $address = self::toBytes($parts[0]);

        if ($address === null || count($parts) > 2) {
            throw new \InvalidArgumentException(sprintf('"%s" is not an IP address or CIDR range.', $range));
        }

        $bits = strlen($address) * 8;
        $prefixLength = $bits;

        if (isset($parts[1])) {
            if (preg_match('/^(0|[1-9][0-9]{0,2})$/D', $parts[1]) !== 1 || (int) $parts[1] > $bits) {
                throw new \InvalidArgumentException(
                    sprintf('"%s" has an invalid prefix length; expected 0 to %d.', $range, $bits)
                );
            }
            $prefixLength = (int) $parts[1];
        }

        if (self::isIpv4Mapped($address)) {
            // A shorter prefix would also cover IPv6 space outside the mapped block, which an IPv4 range cannot say.
            if ($prefixLength < 96) {
                throw new \InvalidArgumentException(
                    sprintf('"%s" is an IPv4-mapped range; its prefix length must be 96 or more.', $range)
                );
            }
            $address = substr($address, 12);
            $prefixLength -= 96;
        }

        return new self($address & self::mask(strlen($address), $prefixLength), $prefixLength);
    }

    /**
     * Whether the address lies in this range. Anything that is not an IP address does not.
     */
    public function contains(string $ip): bool
    {
        $address = self::pack($ip);

        if ($address === null || strlen($address) !== strlen($this->network)) {
            return false;
        }

        return ($address & self::mask(strlen($address), $this->prefixLength)) === $this->network;
    }

    public function __toString(): string
    {
        return inet_ntop($this->network) . '/' . $this->prefixLength;
    }

    /**
     * Packs an address to 4 or 16 bytes, IPv4-mapped IPv6 becoming IPv4.
     *
     * @return string|null Null if the string is not an IP address.
     */
    public static function pack(string $ip): ?string
    {
        $address = self::toBytes($ip);

        if ($address === null) {
            return null;
        }

        return self::isIpv4Mapped($address) ? substr($address, 12) : $address;
    }

    private static function toBytes(string $ip): ?string
    {
        // inet_pton() raises a warning for anything that is not an address.
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return null;
        }

        $address = inet_pton($ip);

        return $address === false ? null : $address;
    }

    private static function isIpv4Mapped(string $address): bool
    {
        return strlen($address) === 16 && str_starts_with($address, self::IPV4_MAPPED_PREFIX);
    }

    private static function mask(int $bytes, int $prefixLength): string
    {
        $mask = str_repeat("\xff", intdiv($prefixLength, 8));

        if ($prefixLength % 8 !== 0) {
            $mask .= chr(0xff << (8 - $prefixLength % 8) & 0xff);
        }

        return str_pad($mask, $bytes, "\0");
    }
}
