<?php

declare(strict_types=1);

namespace Tests\CrisperCode\Utils;

use CrisperCode\Config\FrameworkConfig;
use CrisperCode\Utils\SessionConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tests for SessionConfig.
 */
class SessionConfigTest extends TestCase
{
    private FrameworkConfig $config;

    protected function setUp(): void
    {
        parent::setUp();

        // Clean up any existing session
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }

        $this->config = new FrameworkConfig(
            rootPath: '/tmp',
            appName: 'TestApp'
        );
    }

    protected function tearDown(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }

        parent::tearDown();
    }

    public function testConfigureSetsSecureSessionParameters(): void
    {
        SessionConfig::configure($this->config);

        // Verify session configuration
        $this->assertSame('1', ini_get('session.use_only_cookies'));
        $this->assertSame('0', ini_get('session.use_trans_sid'));
        $this->assertSame('1', ini_get('session.use_strict_mode'));

        // Verify session name (derived from appName 'TestApp' -> 'testapp_session')
        $this->assertSame('testapp_session', session_name());
    }

    public function testConfigureCanBeCalledMultipleTimes(): void
    {
        SessionConfig::configure($this->config);
        SessionConfig::configure($this->config);

        // Should not throw an exception
        $this->assertSame('testapp_session', session_name());
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function secureFlagProvider(): array
    {
        return [
            'production' => ['production', true],
            'staging' => ['staging', true],
            'test' => ['test', true],
            'development' => ['development', false],
        ];
    }

    #[DataProvider('secureFlagProvider')]
    public function testSessionCookieIsSecureUnlessTheEnvironmentIsDevelopment(string $environment, bool $secure): void
    {
        SessionConfig::configure(new FrameworkConfig(rootPath: '/tmp', environment: $environment));

        $params = session_get_cookie_params();

        $this->assertSame($secure, $params['secure']);
        $this->assertTrue($params['httponly']);
        $this->assertSame('Lax', $params['samesite']);
        $this->assertSame('/', $params['path']);
        $this->assertSame(0, $params['lifetime']);
    }

    public function testEverySupportedEnvironmentHasASecureFlagCase(): void
    {
        $covered = array_column(self::secureFlagProvider(), 0);

        $this->assertEqualsCanonicalizing(FrameworkConfig::ENVIRONMENTS, $covered);
    }

    public function testSessionCookieIsSecureWhenTheEnvironmentIsNotGiven(): void
    {
        SessionConfig::configure($this->config);

        $this->assertTrue(session_get_cookie_params()['secure']);
    }

    public function testIdleLifetimeConstantIsWhatGarbageCollectionUses(): void
    {
        SessionConfig::configure($this->config);

        $this->assertSame(86400, SessionConfig::IDLE_LIFETIME_SECONDS);
        $this->assertSame((string) SessionConfig::IDLE_LIFETIME_SECONDS, ini_get('session.gc_maxlifetime'));
    }
}
