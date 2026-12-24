<?php

declare(strict_types=1);

namespace CrisperCode\Utils;

use CrisperCode\Config\FrameworkConfig;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Works out the client IP address of a request.
 *
 * The peer address (REMOTE_ADDR) is the only address a client cannot choose, so it is the
 * answer unless the peer is one of the trusted proxies in FrameworkConfig. With no trusted
 * proxies configured, which is the default, forwarded headers are never read.
 *
 * When the peer is a trusted proxy:
 * - If a client-IP header is configured (for example `Cf-Connecting-Ip`), that header alone
 *   is read. It must hold exactly one IP address; otherwise the peer address is returned.
 * - Otherwise `X-Forwarded-For` is read from the right. Entries that are trusted proxies are
 *   skipped and the first entry that is not is returned; entries further left were supplied
 *   by the client and are never read. An entry that is not an IP address ends the walk and
 *   the peer address is returned. If every entry is a trusted proxy, the leftmost is returned.
 *
 * An entry is judged only by whether it is a trusted proxy, never by being a private or
 * reserved address: a client on a private network is returned as it is.
 *
 * Returned addresses are in canonical form, IPv4-mapped IPv6 as IPv4.
 *
 * @package CrisperCode\Utils
 */
class IpAddressHelper
{
    /**
     * Returned when the request has no peer IP address, as under the CLI or behind a unix socket.
     */
    public const UNKNOWN_IP = '0.0.0.0';

    private const FORWARDED_FOR_HEADER = 'X-Forwarded-For';

    /** @var list<IpRange> */
    private array $trustedProxies;

    private ?string $clientIpHeader;

    public function __construct(FrameworkConfig $config)
    {
        $this->trustedProxies = $config->getTrustedProxies();
        $this->clientIpHeader = $config->getClientIpHeader();
    }

    /**
     * Gets the client IP address of a request, for rate limiting and audit records.
     *
     * @param ServerRequestInterface $request The HTTP request.
     * @return string The client IP address, or UNKNOWN_IP if the request has no peer address.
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
     * Gets the key to count an address under when rate limiting.
     *
     * An IPv4 address is its own key. An IPv6 address is keyed on its /64 network
     * (`2001:db8:1:2::/64`), since one subscriber normally holds at least a whole /64 and
     * can pick any address in it. A string that is not an IP address gives UNKNOWN_IP, so the
     * key is always short enough for a column sized for an address.
     *
     * @param string $ip An IP address, as returned by getClientIp().
     * @return string The rate-limit key.
     */
    public static function rateLimitKey(string $ip): string
    {
        $address = IpRange::pack($ip);

        if ($address === null) {
            return self::UNKNOWN_IP;
        }

        if (strlen($address) === 4) {
            return (string) inet_ntop($address);
        }

        return inet_ntop(substr($address, 0, 8) . str_repeat("\0", 8)) . '/64';
    }

    private function fromSingleHeader(ServerRequestInterface $request, string $header): ?string
    {
        $values = $request->getHeader($header);

        return count($values) === 1 ? self::canonical(trim($values[0])) : null;
    }

    private function fromForwardedFor(ServerRequestInterface $request): ?string
    {
        if (!$request->hasHeader(self::FORWARDED_FOR_HEADER)) {
            return null;
        }

        $entries = explode(',', $request->getHeaderLine(self::FORWARDED_FOR_HEADER));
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

    /**
     * @return string|null The address in canonical form, or null if the string is not an IP address.
     */
    private static function canonical(string $ip): ?string
    {
        $address = IpRange::pack($ip);

        return $address === null ? null : (string) inet_ntop($address);
    }
}
