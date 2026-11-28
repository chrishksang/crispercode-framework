<?php

declare(strict_types=1);

namespace CrisperCode\Diagnostics;

/** Deployed build, from the APP_VERSION / APP_REVISION env vars the image sets. */
final readonly class BuildInfo
{
    /** \z because $ also matches before a trailing newline. */
    private const string RELEASED_VERSION = '/^\d+\.\d+\.\d+\z/';

    private const int SHORT_REVISION_LENGTH = 7;

    /**
     * @param string $githubRepositoryUrl GitHub repository, e.g. https://github.com/owner/repo; a constant, never request input
     */
    public function __construct(
        public string $version,
        public string $revision,
        public string $environment,
        public string $githubRepositoryUrl,
    ) {
    }

    public static function fromEnvironment(string $environment, string $githubRepositoryUrl): self
    {
        return new self(
            version: self::env('APP_VERSION'),
            revision: self::env('APP_REVISION'),
            environment: $environment,
            githubRepositoryUrl: $githubRepositoryUrl,
        );
    }

    /** Null unless the version is exactly X.Y.Z, because it lands in an href. */
    public function releaseUrl(): ?string
    {
        if (!$this->isReleased()) {
            return null;
        }

        return rtrim($this->githubRepositoryUrl, '/') . '/releases/tag/v' . $this->version;
    }

    public function shortRevision(): ?string
    {
        return $this->revision === '' ? null : substr($this->revision, 0, self::SHORT_REVISION_LENGTH);
    }

    /**
     * Release name for error trackers, `package@version` or `package@revision`.
     * Null for an unidentified build, so local runs don't pile into one release.
     */
    public function release(string $package): ?string
    {
        if ($this->isReleased()) {
            return $package . '@' . $this->version;
        }

        return $this->revision === '' ? null : $package . '@' . $this->revision;
    }

    private function isReleased(): bool
    {
        return preg_match(self::RELEASED_VERSION, $this->version) === 1;
    }

    private static function env(string $name): string
    {
        $value = getenv($name);

        return is_string($value) ? trim($value) : '';
    }
}
