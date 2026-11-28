<?php

declare(strict_types=1);

namespace CrisperCode\Diagnostics;

/**
 * Caddy's version isn't exposed in-process, so it is read from the line the
 * image bakes at build time; FrankenPHP's falls back to that line under the CLI.
 */
final readonly class ServerRuntime
{
    public const string DEFAULT_VERSION_FILE = '/etc/frankenphp-version';

    private const array REPORTED_LIMITS = [
        'memory_limit',
        'max_execution_time',
        'upload_max_filesize',
        'post_max_size',
        'max_input_vars',
    ];

    /**
     * @param array<string, ?string> $limits     ini name => value, null when unreadable
     * @param array<string, ?string> $extensions extension name => version, sorted by name
     */
    public function __construct(
        public ?string $frankenphpVersion,
        public ?string $caddyVersion,
        public string $phpVersion,
        public string $sapi,
        public array $limits,
        public array $extensions,
        public bool $opcacheEnabled,
        public ?string $jitMode,
        public string $timezone,
    ) {
    }

    /** @param string $versionFile holds the output of `frankenphp version` */
    public static function fromEnvironment(string $versionFile = self::DEFAULT_VERSION_FILE): self
    {
        // Absent outside the Docker image.
        $line = @file_get_contents($versionFile);

        return self::fromVersionLine($line === false ? null : $line);
    }

    public static function fromVersionLine(?string $line): self
    {
        return new self(
            frankenphpVersion: self::loadedFrankenphpVersion() ?? self::versionOf('FrankenPHP', $line),
            caddyVersion: self::versionOf('Caddy', $line),
            phpVersion: PHP_VERSION,
            sapi: PHP_SAPI,
            limits: self::limits(),
            extensions: self::extensions(),
            opcacheEnabled: self::opcacheEnabled(),
            jitMode: self::iniString('opcache.jit'),
            timezone: date_default_timezone_get(),
        );
    }

    private static function loadedFrankenphpVersion(): ?string
    {
        $version = phpversion('frankenphp');

        return $version === false || $version === '' ? null : ltrim($version, 'v');
    }

    private static function versionOf(string $product, ?string $line): ?string
    {
        if ($line === null) {
            return null;
        }

        $matched = preg_match('/\b' . preg_quote($product, '/') . '\s+v([\d.]+)/', $line, $matches);

        return $matched === 1 ? $matches[1] : null;
    }

    /** @return array<string, ?string> */
    private static function limits(): array
    {
        $limits = [];
        foreach (self::REPORTED_LIMITS as $name) {
            $limits[$name] = self::iniString($name);
        }

        return $limits;
    }

    /**
     * Sorted: load order varies with the ini files.
     *
     * @return array<string, ?string>
     */
    private static function extensions(): array
    {
        $extensions = [];
        foreach (get_loaded_extensions() as $name) {
            $version = phpversion($name);
            $extensions[$name] = $version === false ? null : $version;
        }

        ksort($extensions, SORT_FLAG_CASE | SORT_STRING);

        return $extensions;
    }

    /** The runtime status rather than the ini value, which can be on but inert. */
    private static function opcacheEnabled(): bool
    {
        if (!function_exists('opcache_get_status')) {
            return false;
        }

        $status = @opcache_get_status(false);

        return is_array($status) && ($status['opcache_enabled'] ?? false) === true;
    }

    private static function iniString(string $name): ?string
    {
        $value = ini_get($name);

        return is_string($value) && $value !== '' ? $value : null;
    }
}
