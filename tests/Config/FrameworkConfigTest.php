<?php

declare(strict_types=1);

namespace CrisperCode\Tests\Config;

use CrisperCode\Config\FrameworkConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tests for FrameworkConfig.
 */
class FrameworkConfigTest extends TestCase
{
    private ?string $savedEnv = null;
    private ?string $savedServer = null;
    private string|false $savedProcess = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->savedEnv = $_ENV['ENVIRONMENT'] ?? null;
        $this->savedServer = $_SERVER['ENVIRONMENT'] ?? null;
        $this->savedProcess = getenv('ENVIRONMENT');
    }

    protected function tearDown(): void
    {
        $this->setEnvironment(
            $this->savedEnv,
            $this->savedServer,
            $this->savedProcess === false ? null : $this->savedProcess
        );

        parent::tearDown();
    }

    /**
     * Tests that constructor throws exception for empty system master key.
     */
    public function testConstructorThrowsExceptionForEmptySystemMasterKey(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('System master key cannot be an empty string');

        new FrameworkConfig(
            rootPath: '/tmp',
            systemMasterKey: '',
        );
    }

    /**
     * Tests that constructor accepts null system master key.
     */
    public function testConstructorAcceptsNullSystemMasterKey(): void
    {
        $config = new FrameworkConfig(
            rootPath: '/tmp',
            systemMasterKey: null,
        );

        $this->assertSame('', $config->getSystemMasterKey());
    }

    /**
     * Tests that constructor accepts valid system master key.
     */
    public function testConstructorAcceptsValidSystemMasterKey(): void
    {
        $config = new FrameworkConfig(
            rootPath: '/tmp',
            systemMasterKey: 'valid_key_12345678',
        );

        $this->assertSame('valid_key_12345678', $config->getSystemMasterKey());
    }

    /**
     * Staging is not production: isProduction() is for what only the live site does.
     */
    public function testIsProductionReturnsTrueOnlyForProduction(): void
    {
        $prodConfig = new FrameworkConfig(
            rootPath: '/tmp',
            environment: 'production',
        );

        $devConfig = new FrameworkConfig(
            rootPath: '/tmp',
            environment: 'development',
        );

        $testConfig = new FrameworkConfig(
            rootPath: '/tmp',
            environment: 'test',
        );

        $stagingConfig = new FrameworkConfig(
            rootPath: '/tmp',
            environment: 'staging',
        );

        $this->assertTrue($prodConfig->isProduction());
        $this->assertFalse($devConfig->isProduction());
        $this->assertFalse($testConfig->isProduction());
        $this->assertFalse($stagingConfig->isProduction());
    }

    /**
     * Tests that isDevelopment returns true only for development environment.
     */
    public function testIsDevelopmentReturnsTrueOnlyForDevelopment(): void
    {
        $devConfig = new FrameworkConfig(
            rootPath: '/tmp',
            environment: 'development',
        );

        $prodConfig = new FrameworkConfig(
            rootPath: '/tmp',
            environment: 'production',
        );

        $this->assertTrue($devConfig->isDevelopment());
        $this->assertFalse($prodConfig->isDevelopment());
    }

    /**
     * Tests that constructor does not read environment variables.
     */
    public function testConstructorDoesNotReadEnvironmentVariables(): void
    {
        // Set environment variables
        $_ENV['DB_HOST'] = 'env-host';
        $_ENV['DB_NAME'] = 'env-database';
        $_ENV['DB_USER'] = 'env-user';

        // Create config without explicit values
        $config = new FrameworkConfig(
            rootPath: '/tmp',
        );

        // Should use defaults, not environment variables
        $this->assertSame('localhost', $config->getDbHost());
        $this->assertSame('', $config->getDbName());
        $this->assertSame('', $config->getDbUser());

        // Cleanup
        unset($_ENV['DB_HOST'], $_ENV['DB_NAME'], $_ENV['DB_USER']);
    }

    /**
     * Tests that fromEnvironment reads from $_ENV.
     */
    public function testFromEnvironmentReadsFromEnv(): void
    {
        // Set environment variables
        $_ENV['ENVIRONMENT'] = 'staging';
        $_ENV['DB_DRIVER'] = 'pgsql';
        $_ENV['DB_HOST'] = 'env-host';
        $_ENV['DB_NAME'] = 'env-database';
        $_ENV['DB_USER'] = 'env-user';
        $_ENV['DB_PASSWORD'] = 'env-password';
        $_ENV['DB_PORT'] = '5432';
        $_ENV['SYSTEM_MASTER_KEY'] = 'env-key-12345678';

        $config = FrameworkConfig::fromEnvironment('/tmp', 'TestApp');

        $this->assertSame('staging', $config->getEnvironment());
        $this->assertSame('pgsql', $config->getDbDriver());
        $this->assertSame('env-host', $config->getDbHost());
        $this->assertSame('env-database', $config->getDbName());
        $this->assertSame('env-user', $config->getDbUser());
        $this->assertSame('env-password', $config->getDbPassword());
        $this->assertSame(5432, $config->getDbPort());
        $this->assertSame('env-key-12345678', $config->getSystemMasterKey());

        // Cleanup
        unset($_ENV['ENVIRONMENT'], $_ENV['DB_DRIVER'], $_ENV['DB_HOST'], $_ENV['DB_NAME']);
        unset($_ENV['DB_USER'], $_ENV['DB_PASSWORD'], $_ENV['DB_PORT'], $_ENV['SYSTEM_MASTER_KEY']);
    }

    /**
     * Tests that fromEnvironment falls back to $_SERVER.
     */
    public function testFromEnvironmentFallsBackToServer(): void
    {
        // Set only in $_SERVER
        $_SERVER['DB_HOST'] = 'server-host';

        $config = FrameworkConfig::fromEnvironment('/tmp');

        $this->assertSame('server-host', $config->getDbHost());

        // Cleanup
        unset($_SERVER['DB_HOST']);
    }

    /**
     * Tests that fromEnvironment prefers $_ENV over $_SERVER.
     */
    public function testFromEnvironmentPrefersEnvOverServer(): void
    {
        $_ENV['DB_HOST'] = 'env-host';
        $_SERVER['DB_HOST'] = 'server-host';

        $config = FrameworkConfig::fromEnvironment('/tmp');

        $this->assertSame('env-host', $config->getDbHost());

        // Cleanup
        unset($_ENV['DB_HOST'], $_SERVER['DB_HOST']);
    }

    /**
     * Tests that fromEnvironment supports legacy MYSQL_* variables.
     */
    public function testFromEnvironmentSupportsLegacyMysqlVariables(): void
    {
        $_ENV['MYSQL_HOST'] = 'legacy-host';
        $_ENV['MYSQL_DATABASE'] = 'legacy-db';
        $_ENV['MYSQL_USER'] = 'legacy-user';
        $_ENV['MYSQL_PASSWORD'] = 'legacy-pass';
        $_ENV['MYSQL_PORT'] = '3307';

        $config = FrameworkConfig::fromEnvironment('/tmp');

        $this->assertSame('legacy-host', $config->getDbHost());
        $this->assertSame('legacy-db', $config->getDbName());
        $this->assertSame('legacy-user', $config->getDbUser());
        $this->assertSame('legacy-pass', $config->getDbPassword());
        $this->assertSame(3307, $config->getDbPort());

        // Cleanup
        unset($_ENV['MYSQL_HOST'], $_ENV['MYSQL_DATABASE'], $_ENV['MYSQL_USER']);
        unset($_ENV['MYSQL_PASSWORD'], $_ENV['MYSQL_PORT']);
    }

    /**
     * Tests that fromEnvironment prefers new DB_* variables over legacy MYSQL_*.
     */
    public function testFromEnvironmentPrefersNewVariablesOverLegacy(): void
    {
        $_ENV['DB_HOST'] = 'new-host';
        $_ENV['MYSQL_HOST'] = 'legacy-host';

        $config = FrameworkConfig::fromEnvironment('/tmp');

        $this->assertSame('new-host', $config->getDbHost());

        // Cleanup
        unset($_ENV['DB_HOST'], $_ENV['MYSQL_HOST']);
    }

    /**
     * Tests that fromEnvironment uses default values when env vars not set.
     */
    public function testFromEnvironmentUsesDefaultsWhenNotSet(): void
    {
        // Save and clear environment variables that might be set by bootstrap
        $savedEnv = $_ENV['ENVIRONMENT'] ?? null;
        $savedSystemKey = $_ENV['SYSTEM_MASTER_KEY'] ?? null;
        unset($_ENV['ENVIRONMENT'], $_ENV['SYSTEM_MASTER_KEY']);

        $config = FrameworkConfig::fromEnvironment('/tmp');

        $this->assertSame('production', $config->getEnvironment());
        $this->assertSame('mysql', $config->getDbDriver());
        $this->assertSame('localhost', $config->getDbHost());
        $this->assertSame(3306, $config->getDbPort());

        // Restore environment variables
        if ($savedEnv !== null) {
            $_ENV['ENVIRONMENT'] = $savedEnv;
        }
        if ($savedSystemKey !== null) {
            $_ENV['SYSTEM_MASTER_KEY'] = $savedSystemKey;
        }
    }

    public function testFromEnvironmentAcceptsExplicitVendorPath(): void
    {
        $config = FrameworkConfig::fromEnvironment('/srv/src', 'rns', '/srv/vendor');

        $this->assertSame('/srv/vendor', $config->getVendorPath());
    }

    public function testFromEnvironmentDefaultsVendorPathBelowRoot(): void
    {
        $config = FrameworkConfig::fromEnvironment('/srv/src', 'rns');

        $this->assertSame('/srv/src/vendor', $config->getVendorPath());
    }

    public function testSupportedEnvironments(): void
    {
        $this->assertSame(
            ['production', 'staging', 'test', 'development'],
            FrameworkConfig::ENVIRONMENTS
        );
        $this->assertSame('production', FrameworkConfig::ENVIRONMENT_PRODUCTION);
        $this->assertSame('staging', FrameworkConfig::ENVIRONMENT_STAGING);
        $this->assertSame('test', FrameworkConfig::ENVIRONMENT_TEST);
        $this->assertSame('development', FrameworkConfig::ENVIRONMENT_DEVELOPMENT);
    }

    public function testConstructorAcceptsEverySupportedEnvironment(): void
    {
        foreach (FrameworkConfig::ENVIRONMENTS as $environment) {
            $config = new FrameworkConfig(rootPath: '/tmp', environment: $environment);

            $this->assertSame($environment, $config->getEnvironment());
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unsupportedEnvironmentProvider(): array
    {
        return [
            'another case' => ['Production'],
            'upper case' => ['DEVELOPMENT'],
            'abbreviation' => ['prod'],
            'abbreviated development' => ['dev'],
            'another word for test' => ['testing'],
            'typo' => ['prodution'],
            'local' => ['local'],
            'surrounding space' => [' production'],
            'trailing newline' => ["development\n"],
            'empty' => [''],
        ];
    }

    #[DataProvider('unsupportedEnvironmentProvider')]
    public function testConstructorRejectsAnUnsupportedEnvironment(string $environment): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('production, staging, test, development');

        new FrameworkConfig(rootPath: '/tmp', environment: $environment);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unsupportedEnvironmentVariableProvider(): array
    {
        // An empty variable counts as unset, which is what Compose passes for ENVIRONMENT=${ENVIRONMENT}
        return array_filter(
            self::unsupportedEnvironmentProvider(),
            static fn (array $case): bool => $case[0] !== ''
        );
    }

    #[DataProvider('unsupportedEnvironmentVariableProvider')]
    public function testFromEnvironmentRejectsAnUnsupportedEnvironment(string $environment): void
    {
        $this->setEnvironment($environment, null, null);

        $this->expectException(\InvalidArgumentException::class);

        FrameworkConfig::fromEnvironment('/tmp');
    }

    public function testFromEnvironmentTreatsAnEmptyEnvironmentAsUnset(): void
    {
        $this->setEnvironment('', '', '');

        $this->assertSame('production', FrameworkConfig::fromEnvironment('/tmp')->getEnvironment());
    }

    public function testFromEnvironmentFallsBackToGetenv(): void
    {
        $this->setEnvironment(null, null, 'development');

        $this->assertSame('development', FrameworkConfig::fromEnvironment('/tmp')->getEnvironment());
    }

    public function testFromEnvironmentPrefersTheSuperglobalsOverGetenv(): void
    {
        $this->setEnvironment(null, 'staging', 'development');
        $this->assertSame('staging', FrameworkConfig::fromEnvironment('/tmp')->getEnvironment());

        $this->setEnvironment('test', 'staging', 'development');
        $this->assertSame('test', FrameworkConfig::fromEnvironment('/tmp')->getEnvironment());
    }

    public function testFromEnvironmentRejectsAnUnsupportedValueFromGetenv(): void
    {
        $this->setEnvironment(null, null, 'Production');

        $this->expectException(\InvalidArgumentException::class);

        FrameworkConfig::fromEnvironment('/tmp');
    }

    public function testUnsupportedEnvironmentIsNamedAsGiven(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Environment "prod/eu" is not supported.');

        new FrameworkConfig(rootPath: '/tmp', environment: 'prod/eu');
    }

    public function testFromEnvironmentReadsAnEmptyValueFromGetenvAsEmpty(): void
    {
        $savedEnv = $_ENV['SYSTEM_MASTER_KEY'] ?? null;
        $savedServer = $_SERVER['SYSTEM_MASTER_KEY'] ?? null;
        $savedProcess = getenv('SYSTEM_MASTER_KEY');
        unset($_ENV['SYSTEM_MASTER_KEY'], $_SERVER['SYSTEM_MASTER_KEY']);
        putenv('SYSTEM_MASTER_KEY=');

        try {
            $this->expectException(\InvalidArgumentException::class);
            $this->expectExceptionMessage('System master key cannot be an empty string');

            FrameworkConfig::fromEnvironment('/tmp');
        } finally {
            if ($savedEnv !== null) {
                $_ENV['SYSTEM_MASTER_KEY'] = $savedEnv;
            }
            if ($savedServer !== null) {
                $_SERVER['SYSTEM_MASTER_KEY'] = $savedServer;
            }
            putenv($savedProcess === false ? 'SYSTEM_MASTER_KEY' : 'SYSTEM_MASTER_KEY=' . $savedProcess);
        }
    }

    private function setEnvironment(?string $env, ?string $server, ?string $process): void
    {
        unset($_ENV['ENVIRONMENT'], $_SERVER['ENVIRONMENT']);
        if ($env !== null) {
            $_ENV['ENVIRONMENT'] = $env;
        }
        if ($server !== null) {
            $_SERVER['ENVIRONMENT'] = $server;
        }
        putenv($process === null ? 'ENVIRONMENT' : 'ENVIRONMENT=' . $process);
    }
}
