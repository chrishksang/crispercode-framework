<?php

declare(strict_types=1);

namespace Tests\CrisperCode\Config;

use CrisperCode\Config\FrameworkConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tests for the trusted-proxy and client-IP-header settings of FrameworkConfig.
 */
class FrameworkConfigClientIpTest extends TestCase
{
    private const ENV_KEYS = ['TRUSTED_PROXIES', 'CLIENT_IP_HEADER'];

    /** @var array<string, array{mixed, mixed}> */
    private array $saved = [];

    protected function setUp(): void
    {
        foreach (self::ENV_KEYS as $key) {
            $this->saved[$key] = [$_ENV[$key] ?? null, $_SERVER[$key] ?? null];
            unset($_ENV[$key], $_SERVER[$key]);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->saved as $key => [$env, $server]) {
            unset($_ENV[$key], $_SERVER[$key]);
            if ($env !== null) {
                $_ENV[$key] = $env;
            }
            if ($server !== null) {
                $_SERVER[$key] = $server;
            }
        }
    }

    public function testTrustsNoProxyAndNamesNoHeaderByDefault(): void
    {
        $config = new FrameworkConfig(rootPath: '/tmp');

        $this->assertSame([], $config->getTrustedProxies());
        $this->assertNull($config->getClientIpHeader());
    }

    public function testConstructorTakesExplicitValues(): void
    {
        $config = new FrameworkConfig(
            rootPath: '/tmp',
            trustedProxies: ['172.16.0.0/12', '2400:cb00::/32', '192.0.2.1'],
            clientIpHeader: 'Cf-Connecting-Ip',
        );

        $this->assertSame(
            ['172.16.0.0/12', '2400:cb00::/32', '192.0.2.1/32'],
            array_map(strval(...), $config->getTrustedProxies())
        );
        $this->assertSame('Cf-Connecting-Ip', $config->getClientIpHeader());
    }

    public function testConstructorRejectsMalformedTrustedProxy(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('10.0.0.0/33');

        new FrameworkConfig(rootPath: '/tmp', trustedProxies: ['172.16.0.0/12', '10.0.0.0/33']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidHeaderNames(): array
    {
        return [
            'empty' => [''],
            'with a space' => ['Cf Connecting Ip'],
            'with a colon' => ['Cf-Connecting-Ip:'],
            'with a line break' => ["Cf-Connecting-Ip\r\nX-Other"],
        ];
    }

    #[DataProvider('invalidHeaderNames')]
    public function testConstructorRejectsInvalidClientIpHeaderName(string $name): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new FrameworkConfig(rootPath: '/tmp', trustedProxies: ['172.16.0.0/12'], clientIpHeader: $name);
    }

    public function testConstructorRejectsClientIpHeaderWithoutTrustedProxies(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('trusted proxies');

        new FrameworkConfig(rootPath: '/tmp', clientIpHeader: 'Cf-Connecting-Ip');
    }

    public function testFromEnvironmentTrustsNoProxyWhenUnset(): void
    {
        $config = FrameworkConfig::fromEnvironment('/tmp');

        $this->assertSame([], $config->getTrustedProxies());
        $this->assertNull($config->getClientIpHeader());
    }

    public function testFromEnvironmentReadsTrustedProxiesAndHeader(): void
    {
        $_ENV['TRUSTED_PROXIES'] = ' 172.16.0.0/12, 2400:cb00::/32 ,192.0.2.1,';
        $_ENV['CLIENT_IP_HEADER'] = ' Cf-Connecting-Ip ';

        $config = FrameworkConfig::fromEnvironment('/tmp');

        $this->assertSame(
            ['172.16.0.0/12', '2400:cb00::/32', '192.0.2.1/32'],
            array_map(strval(...), $config->getTrustedProxies())
        );
        $this->assertSame('Cf-Connecting-Ip', $config->getClientIpHeader());
    }

    public function testFromEnvironmentTreatsBlankValuesAsUnset(): void
    {
        $_ENV['TRUSTED_PROXIES'] = '  ';
        $_ENV['CLIENT_IP_HEADER'] = '';

        $config = FrameworkConfig::fromEnvironment('/tmp');

        $this->assertSame([], $config->getTrustedProxies());
        $this->assertNull($config->getClientIpHeader());
    }

    public function testFromEnvironmentRejectsClientIpHeaderWithoutTrustedProxies(): void
    {
        $_ENV['CLIENT_IP_HEADER'] = 'Cf-Connecting-Ip';

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('trusted proxies');

        FrameworkConfig::fromEnvironment('/tmp');
    }

    public function testFromEnvironmentTreatsBlankClientIpHeaderAsUnset(): void
    {
        $_ENV['TRUSTED_PROXIES'] = '172.16.0.0/12';
        $_ENV['CLIENT_IP_HEADER'] = "  \t ";

        $this->assertNull(FrameworkConfig::fromEnvironment('/tmp')->getClientIpHeader());
    }

    public function testFromEnvironmentDoesNotSplitClientIpHeaderOnCommas(): void
    {
        $_ENV['TRUSTED_PROXIES'] = '172.16.0.0/12';
        $_ENV['CLIENT_IP_HEADER'] = 'Cf-Connecting-Ip, X-Real-IP';

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Cf-Connecting-Ip, X-Real-IP');

        FrameworkConfig::fromEnvironment('/tmp');
    }

    public function testFromEnvironmentRejectsMalformedTrustedProxy(): void
    {
        $_ENV['TRUSTED_PROXIES'] = '172.16.0.0/12, private_ranges';

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('private_ranges');

        FrameworkConfig::fromEnvironment('/tmp');
    }
}
