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
 *             baseUrl: 'https://example.com',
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

    private ?string $baseUrl;

    private const BASE_URL_MAX_BYTES = 2048;

    // DNS limits: 253 characters for a name, 63 for each label.
    private const HOST_MAX_LENGTH = 253;

    /**
     * @param string|null $baseUrl Public URL the app is served from, e.g. https://example.com or
     *                             https://example.com/app. Null means none is configured.
     *
     * @throws \InvalidArgumentException If the system master key is empty or the base URL is not valid.
     */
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
        #[\SensitiveParameter] ?string $dbPassword = null,
        ?int $dbPort = null,
        #[\SensitiveParameter] ?string $dbDsn = null,
        #[\SensitiveParameter] ?string $systemMasterKey = null,
        #[\SensitiveParameter] ?string $baseUrl = null,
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

        $this->baseUrl = $baseUrl === null ? null : self::normaliseBaseUrl($baseUrl);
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
        $baseUrl = self::getEnv('BASE_URL');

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
            // An env file that ships `BASE_URL=` means the same as one without the line.
            baseUrl: $baseUrl === '' ? null : $baseUrl,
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

    public function hasBaseUrl(): bool
    {
        return $this->baseUrl !== null;
    }

    /**
     * The public URL the app is served from, without a trailing slash.
     *
     * There is no fallback in any environment: a URL taken from the request's Host header
     * would let whoever sent the request choose where emailed links point.
     *
     * @throws \LogicException If no base URL is configured.
     */
    public function getBaseUrl(): string
    {
        if ($this->baseUrl === null) {
            throw new \LogicException(
                'No base URL is configured. Set BASE_URL, or pass baseUrl to FrameworkConfig, ' .
                'to the public URL of the application, for example https://example.com.'
            );
        }

        return $this->baseUrl;
    }

    /**
     * @throws \InvalidArgumentException If the value is not an absolute http(s) URL made of scheme,
     *                                   host, optional port and optional path.
     */
    private static function normaliseBaseUrl(#[\SensitiveParameter] string $baseUrl): string
    {
        $invalid = static fn (string $reason): \InvalidArgumentException => new \InvalidArgumentException(
            'Base URL ' . $reason . '. Expected an absolute http:// or https:// URL such as ' .
            'https://example.com or https://example.com/app, or null when none is configured.'
        );

        if ($baseUrl === '') {
            throw $invalid('cannot be an empty string');
        }

        if (strlen($baseUrl) > self::BASE_URL_MAX_BYTES) {
            throw $invalid('cannot be longer than ' . self::BASE_URL_MAX_BYTES . ' bytes');
        }

        // parse_url() tolerates these, and browsers read a backslash as a slash.
        if (preg_match('/[\s\x00-\x1f\x7f\\\\]/', $baseUrl) !== 0) {
            throw $invalid('cannot contain whitespace, control characters or backslashes');
        }

        if (str_contains($baseUrl, '?') || str_contains($baseUrl, '#')) {
            throw $invalid('cannot have a query string or a fragment');
        }

        if (preg_match('#\Ahttps?://#i', $baseUrl) !== 1) {
            throw $invalid('must start with http:// or https://');
        }

        $parts = parse_url($baseUrl);
        if ($parts === false || !isset($parts['scheme'], $parts['host'])) {
            throw $invalid('could not be parsed');
        }

        if (array_key_exists('user', $parts) || array_key_exists('pass', $parts)) {
            throw $invalid('cannot contain a username or password');
        }

        $host = strtolower($parts['host']);
        if (!self::isValidHost($host)) {
            throw $invalid('must have a valid host');
        }

        // The port is read from the value itself: parse_url() drops an empty one and rewrites "080" as 80.
        $authority = substr($baseUrl, strlen($parts['scheme']) + 3);
        $authority = substr($authority, 0, strcspn($authority, '/'));
        if (!str_starts_with($authority, $parts['host'])) {
            throw $invalid('could not be parsed');
        }

        $port = substr($authority, strlen($parts['host']));
        if ($port !== '') {
            if (preg_match('/\A:\d{1,5}\z/', $port) !== 1) {
                throw $invalid('has a port that is not a number of up to five digits');
            }

            $number = (int) substr($port, 1);
            if ($number < 1 || $number > 65535) {
                throw $invalid('has a port outside 1 to 65535');
            }
        }

        $path = rtrim($parts['path'] ?? '', '/');
        if ($path !== '' && preg_match('#\A(?:/(?!\.{1,2}(?:/|\z))[A-Za-z0-9._~-]+)+\z#', $path) !== 1) {
            throw $invalid('has a path that is not a plain prefix such as /app');
        }

        return strtolower($parts['scheme']) . '://' . $host . $port . $path;
    }

    private static function isValidHost(string $host): bool
    {
        if (str_starts_with($host, '[')) {
            return str_ends_with($host, ']')
                && filter_var(substr($host, 1, -1), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
        }

        if (strlen($host) > self::HOST_MAX_LENGTH) {
            return false;
        }

        foreach (explode('.', $host) as $label) {
            if (preg_match('/\A[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\z/', $label) !== 1) {
                return false;
            }
        }

        return true;
    }
}
