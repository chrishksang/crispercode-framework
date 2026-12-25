<?php

declare(strict_types=1);

namespace Tests\CrisperCode\Utils;

use CrisperCode\Config\FrameworkConfig;
use CrisperCode\Utils\IpAddressHelper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\NullLogger;
use Slim\Psr7\Factory\ServerRequestFactory;
use Tests\CrisperCode\Fixtures\RecordingLogger;

class IpAddressHelperTest extends TestCase
{
    private const DOCKER = ['172.16.0.0/12'];
    private const PRIVATE_RANGES = ['10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16'];

    /**
     * @param list<string> $trustedProxies
     * @param array<string, string|list<string>> $headers
     */
    #[DataProvider('clientIpCases')]
    public function testGetClientIp(
        array $trustedProxies,
        ?string $clientIpHeader,
        ?string $peer,
        array $headers,
        string $expected
    ): void {
        $helper = new IpAddressHelper(new FrameworkConfig(
            rootPath: '/tmp',
            trustedProxies: $trustedProxies,
            clientIpHeader: $clientIpHeader,
        ), new NullLogger());

        $this->assertSame($expected, $helper->getClientIp(self::request($peer, $headers)));
    }

    /**
     * Each case: trusted proxies, client-IP header, peer address, request headers, expected client IP.
     *
     * @return array<string, array{list<string>, ?string, ?string, array<string, string|list<string>>, string}>
     */
    public static function clientIpCases(): array
    {
        return [
            'default trusts nothing: X-Forwarded-For ignored' => [
                [], null, '172.18.0.1', ['X-Forwarded-For' => '203.0.113.9'], '172.18.0.1',
            ],
            'default trusts nothing: X-Real-IP ignored' => [
                [], null, '172.18.0.1', ['X-Real-IP' => '203.0.113.9'], '172.18.0.1',
            ],
            'default trusts nothing: Cloudflare peer is not special' => [
                [], null, '173.245.48.5', ['X-Forwarded-For' => '203.0.113.9'], '173.245.48.5',
            ],
            'untrusted peer: X-Forwarded-For ignored' => [
                ['10.0.0.0/8'], null, '198.51.100.7', ['X-Forwarded-For' => '6.6.6.6'], '198.51.100.7',
            ],
            'trusted peer: single entry' => [
                self::DOCKER, null, '172.18.0.1', ['X-Forwarded-For' => '203.0.113.9'], '203.0.113.9',
            ],
            'trusted peer given as a bare address' => [
                ['172.18.0.1'], null, '172.18.0.1', ['X-Forwarded-For' => '203.0.113.9'], '203.0.113.9',
            ],
            'bare address does not trust its neighbours' => [
                ['172.18.0.1'], null, '172.18.0.2', ['X-Forwarded-For' => '203.0.113.9'], '172.18.0.2',
            ],
            'trusted peer: client-supplied leftmost entry is not returned' => [
                self::DOCKER, null, '172.18.0.1', ['X-Forwarded-For' => '6.6.6.6, 203.0.113.9'], '203.0.113.9',
            ],
            'multi-hop: trusted hops on the right are skipped' => [
                ['172.16.0.0/12', '198.51.100.0/24'],
                null,
                '172.18.0.1',
                ['X-Forwarded-For' => '6.6.6.6, 203.0.113.9, 198.51.100.4'],
                '203.0.113.9',
            ],
            'X-Forwarded-For sent as several header lines' => [
                self::DOCKER, null, '172.18.0.1', ['X-Forwarded-For' => ['6.6.6.6', '203.0.113.9']], '203.0.113.9',
            ],
            'entries without a space after the comma' => [
                self::DOCKER, null, '172.18.0.1', ['X-Forwarded-For' => '6.6.6.6,203.0.113.9'], '203.0.113.9',
            ],
            'invalid rightmost entry: peer' => [
                self::DOCKER, null, '172.18.0.1', ['X-Forwarded-For' => '203.0.113.9, garbage'], '172.18.0.1',
            ],
            'invalid entry behind a trusted hop: peer' => [
                ['172.16.0.0/12', '198.51.100.0/24'],
                null,
                '172.18.0.1',
                ['X-Forwarded-For' => '203.0.113.9, garbage, 198.51.100.4'],
                '172.18.0.1',
            ],
            'empty entry: peer' => [
                self::DOCKER, null, '172.18.0.1', ['X-Forwarded-For' => '203.0.113.9,'], '172.18.0.1',
            ],
            'entry with a port: peer' => [
                self::DOCKER, null, '172.18.0.1', ['X-Forwarded-For' => '203.0.113.9:4711'], '172.18.0.1',
            ],
            'invalid entry left of the client is never read' => [
                self::DOCKER, null, '172.18.0.1', ['X-Forwarded-For' => 'garbage, 203.0.113.9'], '203.0.113.9',
            ],
            'trusted peer without X-Forwarded-For: peer' => [
                self::DOCKER, null, '172.18.0.1', [], '172.18.0.1',
            ],
            'trusted peer: X-Real-IP is not a fallback' => [
                self::DOCKER, null, '172.18.0.1', ['X-Real-IP' => '203.0.113.9'], '172.18.0.1',
            ],
            'private client outside the trusted ranges is kept' => [
                self::DOCKER, null, '172.18.0.1', ['X-Forwarded-For' => '192.168.1.50'], '192.168.1.50',
            ],
            'every entry trusted: leftmost entry, not the peer' => [
                self::PRIVATE_RANGES,
                null,
                '172.18.0.1',
                ['X-Forwarded-For' => '192.168.1.50, 10.0.0.2'],
                '192.168.1.50',
            ],
            'IPv6 peer inside a trusted IPv6 range' => [
                ['2400:cb00::/32'], null, '2400:cb00::1', ['X-Forwarded-For' => '203.0.113.9'], '203.0.113.9',
            ],
            'IPv6 peer outside the trusted IPv6 range' => [
                ['2400:cb00::/32'], null, '2400:cb01::1', ['X-Forwarded-For' => '203.0.113.9'], '2400:cb01::1',
            ],
            'IPv6 range with a prefix that is not a whole byte: inside' => [
                ['2001:db8:0:8000::/49'],
                null,
                '2001:db8:0:8000::1',
                ['X-Forwarded-For' => '203.0.113.9'],
                '203.0.113.9',
            ],
            'IPv6 range with a prefix that is not a whole byte: outside' => [
                ['2001:db8:0:8000::/49'],
                null,
                '2001:db8:0:7fff::1',
                ['X-Forwarded-For' => '203.0.113.9'],
                '2001:db8:0:7fff::1',
            ],
            'IPv6 peer is not matched by an IPv4 range' => [
                ['0.0.0.0/0'], null, '2001:db8::1', ['X-Forwarded-For' => '203.0.113.9'], '2001:db8::1',
            ],
            'IPv6 client entry is returned in canonical form' => [
                self::DOCKER, null, '172.18.0.1', ['X-Forwarded-For' => '2001:0DB8:0:0:0:0:0:1'], '2001:db8::1',
            ],
            'IPv6 trusted hop in X-Forwarded-For is skipped' => [
                ['172.16.0.0/12', '2400:cb00::/32'],
                null,
                '172.18.0.1',
                ['X-Forwarded-For' => '203.0.113.9, 2400:cb00::5'],
                '203.0.113.9',
            ],
            'IPv4-mapped peer is matched as IPv4' => [
                self::DOCKER, null, '::ffff:172.18.0.5', ['X-Forwarded-For' => '203.0.113.9'], '203.0.113.9',
            ],
            'IPv4-mapped peer is returned as IPv4' => [
                [], null, '::ffff:198.51.100.7', [], '198.51.100.7',
            ],
            'IPv4-mapped trusted hop in X-Forwarded-For is skipped' => [
                self::DOCKER,
                null,
                '172.18.0.1',
                ['X-Forwarded-For' => '203.0.113.9, ::ffff:172.18.0.9'],
                '203.0.113.9',
            ],
            'IPv4-mapped client entry is returned as IPv4' => [
                self::DOCKER, null, '172.18.0.1', ['X-Forwarded-For' => '::ffff:203.0.113.9'], '203.0.113.9',
            ],
            'missing REMOTE_ADDR: forwarded headers are not read' => [
                ['0.0.0.0/0', '::/0'], null, null, ['X-Forwarded-For' => '203.0.113.9'], '0.0.0.0',
            ],
            'missing REMOTE_ADDR: single header is not read' => [
                ['0.0.0.0/0', '::/0'], 'Cf-Connecting-Ip', null, ['Cf-Connecting-Ip' => '203.0.113.9'], '0.0.0.0',
            ],
            'unparseable REMOTE_ADDR' => [
                ['0.0.0.0/0', '::/0'], null, 'unix:', ['X-Forwarded-For' => '203.0.113.9'], '0.0.0.0',
            ],
            'single header: honoured from a trusted peer, X-Forwarded-For not read' => [
                self::DOCKER,
                'Cf-Connecting-Ip',
                '172.18.0.1',
                ['Cf-Connecting-Ip' => '203.0.113.9', 'X-Forwarded-For' => '6.6.6.6'],
                '203.0.113.9',
            ],
            'single header: name is case-insensitive' => [
                self::DOCKER, 'CF-CONNECTING-IP', '172.18.0.1', ['cf-connecting-ip' => '203.0.113.9'], '203.0.113.9',
            ],
            'single header: ignored from an untrusted peer' => [
                self::DOCKER, 'Cf-Connecting-Ip', '198.51.100.7', ['Cf-Connecting-Ip' => '6.6.6.6'], '198.51.100.7',
            ],
            'single header: invalid value' => [
                self::DOCKER, 'Cf-Connecting-Ip', '172.18.0.1', ['Cf-Connecting-Ip' => 'garbage'], '172.18.0.1',
            ],
            'single header: comma-separated value' => [
                self::DOCKER,
                'Cf-Connecting-Ip',
                '172.18.0.1',
                ['Cf-Connecting-Ip' => '6.6.6.6, 203.0.113.9'],
                '172.18.0.1',
            ],
            'single header: sent twice' => [
                self::DOCKER,
                'Cf-Connecting-Ip',
                '172.18.0.1',
                ['Cf-Connecting-Ip' => ['6.6.6.6', '203.0.113.9']],
                '172.18.0.1',
            ],
            'single header: absent, X-Forwarded-For is not a fallback' => [
                self::DOCKER, 'Cf-Connecting-Ip', '172.18.0.1', ['X-Forwarded-For' => '203.0.113.9'], '172.18.0.1',
            ],
            'single header: private client is kept' => [
                self::PRIVATE_RANGES, 'Cf-Connecting-Ip', '172.18.0.1', ['Cf-Connecting-Ip' => '10.1.2.3'], '10.1.2.3',
            ],
            'single header: IPv6 value in canonical form' => [
                self::DOCKER,
                'Cf-Connecting-Ip',
                '172.18.0.1',
                ['Cf-Connecting-Ip' => '2001:0DB8:0:0:0:0:0:1'],
                '2001:db8::1',
            ],
            'single header: X-Real-IP when it is the configured header' => [
                self::DOCKER, 'X-Real-IP', '172.18.0.1', ['X-Real-IP' => '203.0.113.9'], '203.0.113.9',
            ],
        ];
    }

    public function testSingleHeaderValueIsTrimmed(): void
    {
        // A mock, because slim/psr7 trims header values itself
        $request = $this->createMock(ServerRequestInterface::class);
        $request->method('getServerParams')->willReturn(['REMOTE_ADDR' => '172.18.0.1']);
        $request->method('getHeader')->with('Cf-Connecting-Ip')->willReturn(["  203.0.113.9\t"]);

        $helper = new IpAddressHelper(new FrameworkConfig(
            rootPath: '/tmp',
            trustedProxies: self::DOCKER,
            clientIpHeader: 'Cf-Connecting-Ip',
        ), new NullLogger());

        $this->assertSame('203.0.113.9', $helper->getClientIp($request));
    }

    /**
     * @return array<string, array{list<string>, string|null, array<string, string>, int}>
     */
    public static function untrustedProxyCases(): array
    {
        $forwarded = ['X-Forwarded-For' => '203.0.113.9'];

        return [
            'private peer that is not trusted' => [[], '172.18.0.1', $forwarded, 1],
            'loopback peer' => [[], '127.0.0.1', $forwarded, 1],
            'private IPv6 peer' => [[], 'fd00::5', $forwarded, 1],
            'private peer outside the trusted range' => [['10.0.0.0/8'], '172.18.0.1', $forwarded, 1],
            'trusted peer' => [self::DOCKER, '172.18.0.1', $forwarded, 0],
            'private peer without the header' => [[], '172.18.0.1', [], 0],
            'stranger sending the header' => [[], '198.51.100.7', $forwarded, 0],
            'no peer' => [[], null, $forwarded, 0],
        ];
    }

    /**
     * @param list<string> $trustedProxies
     * @param array<string, string> $headers
     */
    #[DataProvider('untrustedProxyCases')]
    public function testAProxyThatIsNotTrustedIsReportedOnce(
        array $trustedProxies,
        ?string $peer,
        array $headers,
        int $warnings
    ): void {
        $logger = new RecordingLogger();
        $helper = new IpAddressHelper(new FrameworkConfig(
            rootPath: '/tmp',
            cachePath: '/nonexistent',
            trustedProxies: $trustedProxies,
        ), $logger);

        $helper->getClientIp(self::request($peer, $headers));
        $helper->getClientIp(self::request($peer, $headers));

        $this->assertCount($warnings, $logger->records);
        foreach ($logger->records as $record) {
            $this->assertSame('warning', $record['level']);
            $this->assertStringContainsString('TRUSTED_PROXIES', $record['message']);
            $this->assertSame(['peer' => $peer], $record['context']);
        }
    }

    public function testAnErrorHandlerThatThrowsDoesNotTurnTheWarningIntoAFailure(): void
    {
        $logger = new RecordingLogger();
        $helper = new IpAddressHelper(new FrameworkConfig(rootPath: '/tmp', cachePath: '/nonexistent'), $logger);

        set_error_handler(static fn (int $level, string $message): never => throw new \ErrorException($message));
        try {
            $ip = $helper->getClientIp(self::request('172.18.0.1', ['X-Forwarded-For' => '203.0.113.9']));
        } finally {
            restore_error_handler();
        }

        $this->assertSame('172.18.0.1', $ip);
        $this->assertCount(1, $logger->records);
    }

    public function testAProxyThatIsNotTrustedIsReportedOnceAnHourAcrossRequests(): void
    {
        $cache = sys_get_temp_dir() . '/ip-helper-' . bin2hex(random_bytes(6));
        mkdir($cache);
        $logger = new RecordingLogger();
        // A new helper each time, as under PHP-FPM.
        $request = static fn (string ...$trusted): string => (new IpAddressHelper(
            new FrameworkConfig(rootPath: '/tmp', cachePath: $cache, trustedProxies: $trusted),
            $logger
        ))->getClientIp(self::request('172.18.0.1', ['X-Forwarded-For' => '203.0.113.9']));

        try {
            $request();
            $request();
            $this->assertCount(1, $logger->records);

            [$marker] = glob($cache . '/*') ?: [''];
            touch($marker, time() - 3601);
            clearstatcache();
            $request();
            $this->assertCount(2, $logger->records);

            // Settings that are changed and still wrong are reported at once.
            $request('10.0.0.0/8');
            $this->assertCount(3, $logger->records);
        } finally {
            array_map(unlink(...), glob($cache . '/*') ?: []);
            rmdir($cache);
        }
    }

    #[DataProvider('rateLimitKeyCases')]
    public function testRateLimitKey(string $ip, string $expected): void
    {
        $this->assertSame($expected, IpAddressHelper::rateLimitKey($ip));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function rateLimitKeyCases(): array
    {
        return [
            'IPv4 is its own key' => ['203.0.113.9', '203.0.113.9'],
            'IPv4-mapped IPv6 keys as IPv4' => ['::ffff:203.0.113.9', '203.0.113.9'],
            'IPv6 keys on its /64' => ['2001:db8:1:2:3:4:5:6', '2001:db8:1:2::/64'],
            'another host in the same /64' => ['2001:db8:1:2:ffff:ffff:ffff:ffff', '2001:db8:1:2::/64'],
            'a neighbouring /64' => ['2001:db8:1:3::1', '2001:db8:1:3::/64'],
            'IPv6 written in full' => ['2001:0DB8:0001:0002:0000:0000:0000:0001', '2001:db8:1:2::/64'],
            'IPv6 loopback' => ['::1', '::/64'],
            'a key is left as it is' => ['2001:db8:1:2::/64', '2001:db8:1:2::/64'],
            'a network of another size too' => ['203.0.113.0/24', '203.0.113.0/24'],
            'a malformed network' => ['2001:db8::/129', '0.0.0.0'],
            'unknown-address placeholder' => ['0.0.0.0', '0.0.0.0'],
            'not an address' => ['garbage', '0.0.0.0'],
            'empty string' => ['', '0.0.0.0'],
            'address with a port' => ['203.0.113.9:4711', '0.0.0.0'],
        ];
    }

    /**
     * @param array<string, string|list<string>> $headers
     */
    private static function request(?string $peer, array $headers): ServerRequestInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest(
            'GET',
            '/',
            $peer === null ? [] : ['REMOTE_ADDR' => $peer]
        );

        foreach ($headers as $name => $values) {
            foreach ((array) $values as $value) {
                $request = $request->withAddedHeader($name, $value);
            }
        }

        return $request;
    }
}
