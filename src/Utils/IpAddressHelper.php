<?php

declare(strict_types=1);

namespace CrisperCode\Utils;

use CrisperCode\Config\FrameworkConfig;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Works out the client IP address of a request.
 *
 * A client can send any forwarded header, so they are read only when the peer (REMOTE_ADDR) is a
 * trusted proxy. X-Forwarded-For is read from the right because entries left of the first untrusted
 * one were supplied by the client. A header that cannot be resolved gives the peer address.
 *
 * Private and reserved addresses are not special: a client on a private network is returned as it is.
 *
 * @package CrisperCode\Utils
 */
class IpAddressHelper
{
    /** Returned when there is no peer IP address, as under the CLI or behind a unix socket. */
    public const UNKNOWN_IP = '0.0.0.0';

    /** @var list<IpRange> */
    private array $trustedProxies;

    private ?string $clientIpHeader;

    public function __construct(FrameworkConfig $config)
    {
        $this->trustedProxies = $config->getTrustedProxies();
        $this->clientIpHeader = $config->getClientIpHeader();
    }

    /**
     * @return string In canonical form, IPv4-mapped IPv6 as IPv4; UNKNOWN_IP if there is no peer address.
     */
    public function getClientIp(ServerRequestInterface $request): string
    {
        $remoteAddr = $request->getServerParams()['REMOTE_ADDR'] ?? null;
        $peer = is_string($remoteAddr) ? self::canonical($remoteAddr) : null;

        if ($peer === null) {
            return self::UNKNOWN_IP;
        }

        if (!$this->isTrustedProxy($peer)) {
            return $peer;
        }

        if ($this->clientIpHeader !== null) {
            return $this->fromSingleHeader($request, $this->clientIpHeader) ?? $peer;
        }

        return $this->fromForwardedFor($request) ?? $peer;
    }

    /**
     * The key to count an address under when rate limiting: IPv6 by its /64 network, because one
     * subscriber can use any address in it. A key is returned as it is; anything else gives UNKNOWN_IP.
     */
    public static function rateLimitKey(string $ip): string
    {
        $address = self::normalise($ip) ?? self::UNKNOWN_IP;

        return str_contains($address, ':') && !str_contains($address, '/')
            ? (string) IpRange::fromString($address . '/64')
            : $address;
    }

    /**
     * An IP address or a network (address/prefix length) in canonical form, which is at most 45 characters.
     *
     * @return string|null Null if the string is neither.
     */
    public static function normalise(string $ip): ?string
    {
        $address = self::canonical($ip);
        if ($address !== null) {
            return $address;
        }

        try {
            return (string) IpRange::fromString($ip);
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    private function fromSingleHeader(ServerRequestInterface $request, string $header): ?string
    {
        $values = $request->getHeader($header);

        return count($values) === 1 ? self::canonical(trim($values[0])) : null;
    }

    private function fromForwardedFor(ServerRequestInterface $request): ?string
    {
        $entries = explode(',', $request->getHeaderLine('X-Forwarded-For'));
        $client = null;

        foreach (array_reverse($entries) as $entry) {
            $client = self::canonical(trim($entry));

            if ($client === null || !$this->isTrustedProxy($client)) {
                return $client;
            }
        }

        return $client;
    }

    private function isTrustedProxy(string $ip): bool
    {
        foreach ($this->trustedProxies as $range) {
            if ($range->contains($ip)) {
                return true;
            }
        }

        return false;
    }

    /** @return string|null Null if the string is not an IP address. */
    private static function canonical(string $ip): ?string
    {
        $address = IpRange::pack($ip);

        return $address === null ? null : (string) inet_ntop($address);
    }
}
