<?php

declare(strict_types=1);

namespace CrisperCode\Utils;

use CrisperCode\Config\FrameworkConfig;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;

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

    private readonly string $warningMarker;
    private int $nextWarning = 0;

    public function __construct(FrameworkConfig $config, private readonly LoggerInterface $logger)
    {
        $this->trustedProxies = $config->getTrustedProxies();
        $this->clientIpHeader = $config->getClientIpHeader();
        // Named after the setting, so that one changed and still wrong is reported at once
        $this->warningMarker = $config->getCachePath() . '/untrusted-proxy-'
            . hash('xxh32', implode(',', $this->trustedProxies));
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
            $this->warnOfUntrustedProxy($request, $peer);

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

    /**
     * Only for a peer on a private network, which is where a proxy is; from anywhere else the header is
     * a stranger's. Every request through that proxy would repeat it, so once an hour is enough.
     */
    private function warnOfUntrustedProxy(ServerRequestInterface $request, string $peer): void
    {
        $public = filter_var($peer, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
        if (time() < $this->nextWarning || $public || !$request->hasHeader('X-Forwarded-For')) {
            return;
        }

        $this->nextWarning = time() + 3600;
        // A file, because under PHP-FPM nothing else outlives the request. Without a cache directory, it repeats.
        try {
            if ((int) @filemtime($this->warningMarker) > time() - 3600) {
                return;
            }
            @touch($this->warningMarker);
        } catch (\Throwable) {
            // An app's error handler may throw in spite of the @.
        }

        $this->logger->warning(
            'X-Forwarded-For was ignored, as its sender is not a trusted proxy. If it is this app\'s proxy, add it to'
            . ' trustedProxies (TRUSTED_PROXIES): until then all visitors share its address and one login lockout.',
            ['peer' => $peer]
        );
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
