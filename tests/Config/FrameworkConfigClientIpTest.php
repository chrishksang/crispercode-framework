<?php

declare(strict_types=1);

namespace Tests\CrisperCode\Config;

use CrisperCode\Config\FrameworkConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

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

    /**
     * @return array<string, array{string, string}>
     */
    public static function unusableHeaderNames(): array
    {
        return [
            'a list' => ['X-Forwarded-For', 'Leave it unset'],
            'a list, in another case' => ['x-forwarded-for', 'Leave it unset'],
            'server param' => ['HTTP_CF_CONNECTING_IP', 'as the proxy sends it'],
            'server param, in another case' => ['http_x_real_ip', 'as the proxy sends it'],
        ];
    }

    #[DataProvider('unusableHeaderNames')]
    public function testConstructorRejectsAClientIpHeaderThatCannotWork(string $name, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        new FrameworkConfig(rootPath: '/tmp', trustedProxies: ['172.16.0.0/12'], clientIpHeader: $name);
    }

    public function testConstructorRejectsClientIpHeaderWithoutTrustedProxies(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('trusted proxies');

        new FrameworkConfig(rootPath: '/tmp', clientIpHeader: 'Cf-Connecting-Ip');
    }

    /**
     * @return array<string, array{array<string, string>, list<string>}>
     */
    public static function unsetOrBlankVariables(): array
    {
        return [
            'both unset' => [[], []],
            'both blank' => [['TRUSTED_PROXIES' => '  ', 'CLIENT_IP_HEADER' => ''], []],
            'header blank' => [
                ['TRUSTED_PROXIES' => '172.16.0.0/12', 'CLIENT_IP_HEADER' => "  \t "],
                ['172.16.0.0/12'],
            ],
        ];
    }

    /**
     * @param array<string, string> $env
     * @param list<string> $expectedProxies
     */
    #[DataProvider('unsetOrBlankVariables')]
    public function testFromEnvironmentTreatsBlankValuesAsUnset(array $env, array $expectedProxies): void
    {
        $_ENV = $env + $_ENV;

        $config = FrameworkConfig::fromEnvironment('/tmp');

        $this->assertSame($expectedProxies, array_map(strval(...), $config->getTrustedProxies()));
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

    /**
     * @return array<string, array{array<string, string>, string}>
     */
    public static function refusedVariables(): array
    {
        return [
            'header without proxies' => [['CLIENT_IP_HEADER' => 'Cf-Connecting-Ip'], 'trusted proxies'],
            'list of headers' => [
                ['TRUSTED_PROXIES' => '172.16.0.0/12', 'CLIENT_IP_HEADER' => 'Cf-Connecting-Ip, X-Real-IP'],
                'Cf-Connecting-Ip, X-Real-IP',
            ],
            'malformed proxy' => [['TRUSTED_PROXIES' => '172.16.0.0/12, private_ranges'], 'private_ranges'],
        ];
    }

    /**
     * @param array<string, string> $env
     */
    #[DataProvider('refusedVariables')]
    public function testFromEnvironmentRefuses(array $env, string $message): void
    {
        $_ENV = $env + $_ENV;

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        FrameworkConfig::fromEnvironment('/tmp');
    }
}
