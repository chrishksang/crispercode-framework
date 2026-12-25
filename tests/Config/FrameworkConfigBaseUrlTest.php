<?php

declare(strict_types=1);

namespace CrisperCode\Tests\Config;

use CrisperCode\Config\FrameworkConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class FrameworkConfigBaseUrlTest extends TestCase
{
    /** @var array<string, string|null> */
    private array $savedEnv = [];

    /** @var array<string, string|null> */
    private array $savedServer = [];

    /** @var array<string, string|false> */
    private array $savedProcess = [];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['BASE_URL', 'ENVIRONMENT', 'HTTP_HOST', 'HTTP_X_FORWARDED_HOST', 'SERVER_NAME'] as $key) {
            $this->savedEnv[$key] = $_ENV[$key] ?? null;
            $this->savedServer[$key] = $_SERVER[$key] ?? null;
            $this->savedProcess[$key] = getenv($key);
            unset($_ENV[$key], $_SERVER[$key]);
            putenv($key);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->savedEnv as $key => $value) {
            unset($_ENV[$key]);
            if ($value !== null) {
                $_ENV[$key] = $value;
            }
        }
        foreach ($this->savedServer as $key => $value) {
            unset($_SERVER[$key]);
            if ($value !== null) {
                $_SERVER[$key] = $value;
            }
        }
        foreach ($this->savedProcess as $key => $value) {
            putenv($value === false ? $key : $key . '=' . $value);
        }

        parent::tearDown();
    }

    /**
     * A valid host of exactly the given length, made of labels no longer than 63 characters.
     */
    private static function hostOfLength(int $length): string
    {
        $host = '';
        while (strlen($host) + 64 < $length) {
            $host .= str_repeat('a', 63) . '.';
        }

        return $host . str_repeat('b', $length - strlen($host));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function acceptedBaseUrls(): array
    {
        return [
            'https origin' => ['https://example.com', 'https://example.com'],
            'http origin' => ['http://example.com', 'http://example.com'],
            'trailing slash' => ['https://example.com/', 'https://example.com'],
            'several trailing slashes' => ['https://example.com///', 'https://example.com'],
            'port' => ['http://localhost:8182', 'http://localhost:8182'],
            'port and trailing slash' => ['http://localhost:8182/', 'http://localhost:8182'],
            'path prefix' => ['https://example.com/app', 'https://example.com/app'],
            'path prefix with trailing slash' => ['https://example.com/app/', 'https://example.com/app'],
            'nested path prefix' => ['https://example.com/a/b-c_d.e~f', 'https://example.com/a/b-c_d.e~f'],
            'scheme and host lowercased' => ['HTTPS://Example.COM/App', 'https://example.com/App'],
            'subdomain' => ['https://notes.example.co.uk', 'https://notes.example.co.uk'],
            'single label host' => ['http://app:8080', 'http://app:8080'],
            'ipv4 host' => ['http://127.0.0.1:8182', 'http://127.0.0.1:8182'],
            'ipv6 host' => ['http://[::1]:8182', 'http://[::1]:8182'],
            'port with a leading zero is kept as written' => ['https://example.com:080', 'https://example.com:080'],
            'lowest port' => ['https://example.com:1', 'https://example.com:1'],
            'highest port' => ['https://example.com:65535/', 'https://example.com:65535'],
            'ipv6 host without a port' => ['http://[::1]/app/', 'http://[::1]/app'],
            'numeric-looking host' => ['https://127.1', 'https://127.1'],
            'punycode host' => ['https://xn--bcher-kva.example', 'https://xn--bcher-kva.example'],
            'label of 63 characters' => [
                'https://' . str_repeat('a', 63) . '.example',
                'https://' . str_repeat('a', 63) . '.example',
            ],
            'host of 253 characters' => [
                'https://' . self::hostOfLength(253),
                'https://' . self::hostOfLength(253),
            ],
            'value of 2048 bytes' => [
                'https://example.com/' . str_repeat('a', 2028),
                'https://example.com/' . str_repeat('a', 2028),
            ],
        ];
    }

    #[DataProvider('acceptedBaseUrls')]
    public function testConstructorNormalisesAcceptedBaseUrl(string $given, string $expected): void
    {
        $config = new FrameworkConfig(rootPath: '/tmp', baseUrl: $given);

        $this->assertSame($expected, $config->getBaseUrl());
        $this->assertTrue($config->hasBaseUrl());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function rejectedBaseUrls(): array
    {
        return [
            'empty string' => [''],
            'whitespace only' => ['   '],
            'no scheme' => ['example.com'],
            'no scheme with path' => ['example.com/app'],
            'scheme-relative' => ['//example.com'],
            'path only' => ['/app'],
            'javascript scheme' => ['javascript:alert(1)'],
            'javascript scheme with authority' => ['javascript://example.com/%0aalert(1)'],
            'data scheme' => ['data:text/html,hello'],
            'ftp scheme' => ['ftp://example.com'],
            'file scheme' => ['file:///etc/passwd'],
            'scheme without slashes' => ['https:example.com'],
            'no host' => ['https://'],
            'no host with path' => ['https:///app'],
            'no host with port' => ['https://:8080'],
            'query' => ['https://example.com?next=1'],
            'query after path' => ['https://example.com/app?next=1'],
            'empty query' => ['https://example.com?'],
            'fragment' => ['https://example.com#top'],
            'fragment after path' => ['https://example.com/app#top'],
            'empty fragment' => ['https://example.com#'],
            'userinfo' => ['https://user@example.com'],
            'userinfo with password' => ['https://user:secret@example.com'],
            'empty userinfo' => ['https://@example.com'],
            'userinfo disguising the host' => ['https://example.com@evil.example'],
            'backslash host confusion' => ['https://example.com\\@evil.example'],
            'leading whitespace' => [' https://example.com'],
            'trailing whitespace' => ['https://example.com '],
            'space in host' => ['https://exa mple.com'],
            'newline' => ["https://example.com\nhttps://evil.example"],
            'carriage return' => ["https://example.com\r\n"],
            'null byte' => ["https://example.com\0"],
            'markup in host' => ['https://example.com"><script>'],
            'markup in path' => ['https://example.com/"><script>'],
            'port out of range' => ['https://example.com:99999'],
            'non-numeric port' => ['https://example.com:abc'],
            'empty port' => ['https://example.com:'],
            'dot segment in path' => ['https://example.com/app/../admin'],
            'empty path segment' => ['https://example.com/a//b'],
            'unbracketed ipv6' => ['http://::1'],
            'host starting with a dot' => ['https://.example.com'],
            'host with empty label' => ['https://example..com'],
            'bracketed hostname' => ['https://[evil.example]'],
            'bracketed ipv4' => ['https://[1.2.3.4]'],
            'unclosed bracket' => ['https://[::1'],
            'percent-encoded slash in path' => ['https://example.com/a%2fb'],
            'percent-encoded dot segment' => ['https://example.com/%2e%2e'],
            'underscore in host' => ['https://my_host'],
            'trailing dot on host' => ['https://example.com.'],
            'space before port' => ['https://example.com: 80'],
            'tab in host' => ["https://exa\tmple.com"],
            'backslash in path' => ['https://example.com/a\\b'],
            // parse_url() turns a control character into "_", which the path rule would then accept.
            'control character in path' => ["https://example.com/a\x01b"],
            'newline in path' => ["https://example.com/a\nb"],
            'tab in path' => ["https://example.com/a\tb"],
            'delete character in path' => ["https://example.com/a\x7fb"],
            'null byte in path' => ["https://example.com/a\0b"],
            'port zero' => ['https://example.com:0'],
            'port of zeros' => ['https://example.com:00000'],
            'port above 65535' => ['https://example.com:65536'],
            'port of six digits' => ['https://example.com:000080'],
            'signed port' => ['https://example.com:+80'],
            'negative port' => ['https://example.com:-80'],
            'port with trailing dot' => ['https://example.com:8080.'],
            'port with a letter' => ['https://example.com:80a'],
            'two ports' => ['https://example.com:80:80'],
            'empty port on ipv6 host' => ['http://[::1]:'],
            'text after ipv6 bracket' => ['http://[::1]evil.example'],
            'label of 64 characters' => ['https://' . str_repeat('a', 64) . '.example'],
            'host of 254 characters' => ['https://' . self::hostOfLength(254)],
            'value of 2049 bytes' => ['https://example.com/' . str_repeat('a', 2029)],
            'trailing newline' => ["https://example.com\n"],
            'label ending with a hyphen' => ['https://example-.com'],
            'label starting with a hyphen' => ['https://-example.com'],
        ];
    }

    #[DataProvider('rejectedBaseUrls')]
    public function testConstructorRejectsInvalidBaseUrl(string $given): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Base URL');

        new FrameworkConfig(rootPath: '/tmp', baseUrl: $given);
    }

    public function testRejectedBaseUrlFailsInDevelopmentToo(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new FrameworkConfig(rootPath: '/tmp', environment: 'development', baseUrl: 'example.com');
    }

    public function testNullBaseUrlBuildsAConfigThatHasNone(): void
    {
        $config = new FrameworkConfig(rootPath: '/tmp', baseUrl: null);

        $this->assertFalse($config->hasBaseUrl());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function environments(): array
    {
        return [
            'production' => ['production'],
            'staging' => ['staging'],
            'test' => ['test'],
            'development' => ['development'],
        ];
    }

    #[DataProvider('environments')]
    public function testGetBaseUrlThrowsWhenNoneIsConfigured(string $environment): void
    {
        $config = new FrameworkConfig(rootPath: '/tmp', environment: $environment);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('BASE_URL');

        $config->getBaseUrl();
    }

    #[DataProvider('environments')]
    public function testGetBaseUrlNeverFallsBackToTheRequest(string $environment): void
    {
        $_SERVER['HTTP_HOST'] = 'evil.example';
        $_SERVER['HTTP_X_FORWARDED_HOST'] = 'evil.example';
        $_SERVER['SERVER_NAME'] = 'evil.example';

        $config = new FrameworkConfig(rootPath: '/tmp', environment: $environment);

        try {
            $baseUrl = $config->getBaseUrl();
            $this->fail('Expected no base URL, got ' . $baseUrl);
        } catch (\LogicException $e) {
            $this->assertStringNotContainsString('evil.example', $e->getMessage());
        }
    }

    public function testConfiguredBaseUrlIgnoresTheRequest(): void
    {
        $_SERVER['HTTP_HOST'] = 'evil.example';
        $_SERVER['HTTP_X_FORWARDED_HOST'] = 'evil.example';
        $_SERVER['SERVER_NAME'] = 'evil.example';

        $config = new FrameworkConfig(rootPath: '/tmp', baseUrl: 'https://example.com');

        $this->assertSame('https://example.com', $config->getBaseUrl());
    }

    public function testFromEnvironmentReadsBaseUrl(): void
    {
        $_ENV['BASE_URL'] = 'https://example.com/';

        $config = FrameworkConfig::fromEnvironment('/tmp');

        $this->assertSame('https://example.com', $config->getBaseUrl());
    }

    public function testFromEnvironmentFallsBackToServerForBaseUrl(): void
    {
        $_SERVER['BASE_URL'] = 'https://example.com';

        $config = FrameworkConfig::fromEnvironment('/tmp');

        $this->assertSame('https://example.com', $config->getBaseUrl());
    }

    public function testFromEnvironmentRejectsInvalidBaseUrl(): void
    {
        $_ENV['BASE_URL'] = 'example.com';

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Base URL');

        FrameworkConfig::fromEnvironment('/tmp');
    }

    public function testFromEnvironmentWithoutBaseUrlHasNone(): void
    {
        $config = FrameworkConfig::fromEnvironment('/tmp');

        $this->assertFalse($config->hasBaseUrl());
    }

    /**
     * An env file that ships `BASE_URL=` is the same as one that leaves the line out.
     */
    public function testFromEnvironmentTreatsEmptyBaseUrlAsNotConfigured(): void
    {
        $_ENV['BASE_URL'] = '';

        $config = FrameworkConfig::fromEnvironment('/tmp');

        $this->assertFalse($config->hasBaseUrl());
        $this->expectException(\LogicException::class);
        $config->getBaseUrl();
    }
}
