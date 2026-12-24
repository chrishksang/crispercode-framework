<?php

declare(strict_types=1);

namespace CrisperCode\Config;

/**
 * Central configuration for the CrisperCode framework.
 *
 * This class provides all configurable paths and settings that the framework needs.
 * Applications should create an instance with their specific configuration and
 * register it in the DI container.
 *
 * The constructor accepts explicit configuration values only. To create a config
 * from environment variables, use the static fromEnvironment() method.
 *
 * Example usage in bootstrap.php:
 *
 *     FrameworkConfig::class => factory(function (): FrameworkConfig {
 *         return new FrameworkConfig(
 *             rootPath: ROOT_PATH,
 *             environment: 'production',
 *             appName: 'MyApp',
 *         );
 *     }),
 *
 * Or from environment variables:
 *
 *     FrameworkConfig::class => factory(function (): FrameworkConfig {
 *         return FrameworkConfig::fromEnvironment(
 *             rootPath: ROOT_PATH,
 *             appName: 'MyApp',
 *         );
 *     }),
 */
class FrameworkConfig
{
    public const string ENVIRONMENT_PRODUCTION = 'production';
    public const string ENVIRONMENT_STAGING = 'staging';
    public const string ENVIRONMENT_TEST = 'test';
    public const string ENVIRONMENT_DEVELOPMENT = 'development';

    /**
     * The only values the environment may take, compared exactly.
     *
     * Development alone relaxes security: it shows error details and drops the session cookie's Secure flag.
     *
     * @var list<string>
     */
    public const array ENVIRONMENTS = [
        self::ENVIRONMENT_PRODUCTION,
        self::ENVIRONMENT_STAGING,
        self::ENVIRONMENT_TEST,
        self::ENVIRONMENT_DEVELOPMENT,
    ];

    private string $rootPath;
    private string $environment;
    private string $appName;
    private string $sessionName;
    private string $templatesPath;
    private string $cachePath;
    private string $staticPath;
    private string $vendorPath;
    private string $storagePath;
    private string $uploadPath;

    // Database configuration
    private string $dbDriver;
    private string $dbHost;
    private string $dbName;
    private string $dbUser;
    private string $dbPassword;
    private int $dbPort;
    private ?string $dbDsn;

    // Security
    private string $systemMasterKey;

    public function __construct(
        string $rootPath,
        string $environment = 'production',
        string $appName = 'Application',
        ?string $sessionName = null,
        ?string $templatesPath = null,
        ?string $cachePath = null,
        ?string $staticPath = null,
        ?string $vendorPath = null,
        ?string $storagePath = null,
        ?string $uploadPath = null,
        ?string $dbDriver = null,
        ?string $dbHost = null,
        ?string $dbName = null,
        ?string $dbUser = null,
        ?string $dbPassword = null,
        ?int $dbPort = null,
        ?string $dbDsn = null,
        ?string $systemMasterKey = null,
    ) {
        $this->rootPath = rtrim($rootPath, '/');

        // A misspelt environment must stop the app, not run it as some unintended one
        if (!in_array($environment, self::ENVIRONMENTS, true)) {
            throw new \InvalidArgumentException(sprintf(
                'Environment %s is not supported. Use one of: %s.',
                json_encode($environment, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES),
                implode(', ', self::ENVIRONMENTS)
            ));
        }
        $this->environment = $environment;
        $this->appName = $appName;

        // Session name defaults to lowercase app name with _session suffix
        $this->sessionName = $sessionName ?? strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $appName)) . '_session';

        // Paths default to standard locations relative to rootPath
        $this->templatesPath = $templatesPath ?? $this->rootPath . '/templates';
        $this->cachePath = $cachePath ?? $this->rootPath . '/cache';
        $this->staticPath = $staticPath ?? $this->rootPath . '/static';
        $this->vendorPath = $vendorPath ?? $this->rootPath . '/vendor';
        $this->storagePath = $storagePath ?? $this->rootPath . '/storage';
        $this->uploadPath = $uploadPath ?? $this->storagePath . '/uploads';

        // Database configuration - explicit values only, no environment reading
        $this->dbDriver = $dbDriver ?? 'mysql';
        $this->dbHost = $dbHost ?? 'localhost';
        $this->dbName = $dbName ?? '';
        $this->dbUser = $dbUser ?? '';
        $this->dbPassword = $dbPassword ?? '';
        $this->dbPort = $dbPort ?? 3306;
        $this->dbDsn = $dbDsn;

        // Security - require explicit system master key
        if ($systemMasterKey !== null && $systemMasterKey === '') {
            throw new \InvalidArgumentException(
                'System master key cannot be an empty string. ' .
                'Either provide a non-empty key or pass null to indicate no encryption is configured.'
            );
        }
        $this->systemMasterKey = $systemMasterKey ?? '';
    }

    /**
     * Create a configuration instance from environment variables.
     * Useful for quick setup where all config comes from env.
     *
     * Reads from $_ENV (preferred) with fallback to $_SERVER, then getenv().
     *
     * ENVIRONMENT must be one of self::ENVIRONMENTS; unset or empty means production.
     *
     * @throws \InvalidArgumentException If ENVIRONMENT holds any other value.
     */
    public static function fromEnvironment(
        string $rootPath,
        string $appName = 'Application',
        ?string $vendorPath = null
    ): self {
        $environment = self::getEnv('ENVIRONMENT') ?? '';

        return new self(
            rootPath: $rootPath,
            environment: $environment === '' ? self::ENVIRONMENT_PRODUCTION : $environment,
            appName: $appName,
            vendorPath: $vendorPath,
            dbDriver: self::getEnv('DB_DRIVER'),
            dbHost: self::getEnv('DB_HOST') ?? self::getEnv('MYSQL_HOST'),
            dbName: self::getEnv('DB_NAME') ?? self::getEnv('MYSQL_DATABASE'),
            dbUser: self::getEnv('DB_USER') ?? self::getEnv('MYSQL_USER'),
            dbPassword: self::getEnv('DB_PASSWORD') ?? self::getEnv('MYSQL_PASSWORD'),
            dbPort: self::getEnv('DB_PORT') !== null
                ? (int) self::getEnv('DB_PORT')
                : (self::getEnv('MYSQL_PORT') !== null ? (int) self::getEnv('MYSQL_PORT') : null),
            dbDsn: self::getEnv('DB_DSN'),
            systemMasterKey: self::getEnv('SYSTEM_MASTER_KEY'),
        );
    }

    /**
     * Get environment variable from $_ENV, $_SERVER or getenv(), in that order.
     *
     * @param string $key Environment variable name.
     * @return string|null The value or null if not set.
     */
    private static function getEnv(string $key): ?string
    {
        $value = $_ENV[$key] ?? $_SERVER[$key] ?? null;
        if ($value !== null) {
            return $value;
        }

        // $_ENV is empty unless variables_order has E, and neither superglobal sees putenv()
        $value = getenv($key);

        return $value === false ? null : $value;
    }

    public function getRootPath(): string
    {
        return $this->rootPath;
    }

    public function getEnvironment(): string
    {
        return $this->environment;
    }

    public function isDevelopment(): bool
    {
        return $this->environment === self::ENVIRONMENT_DEVELOPMENT;
    }

    /**
     * True for production only, so not for staging. Whether to relax a safeguard is a question for isDevelopment().
     */
    public function isProduction(): bool
    {
        return $this->environment === self::ENVIRONMENT_PRODUCTION;
    }

    public function getAppName(): string
    {
        return $this->appName;
    }

    public function getSessionName(): string
    {
        return $this->sessionName;
    }

    public function getTemplatesPath(): string
    {
        return $this->templatesPath;
    }

    public function getCachePath(): string
    {
        return $this->cachePath;
    }

    public function getStaticPath(): string
    {
        return $this->staticPath;
    }

    public function getVendorPath(): string
    {
        return $this->vendorPath;
    }

    public function getStoragePath(): string
    {
        return $this->storagePath;
    }

    public function getUploadPath(): string
    {
        return $this->uploadPath;
    }

    public function getDbDriver(): string
    {
        return $this->dbDriver;
    }

    public function getDbHost(): string
    {
        return $this->dbHost;
    }

    public function getDbName(): string
    {
        return $this->dbName;
    }

    public function getDbUser(): string
    {
        return $this->dbUser;
    }

    public function getDbPassword(): string
    {
        return $this->dbPassword;
    }

    public function getDbPort(): int
    {
        return $this->dbPort;
    }

    public function getDbDsn(): ?string
    {
        return $this->dbDsn;
    }

    public function getSystemMasterKey(): string
    {
        return $this->systemMasterKey;
    }
}
