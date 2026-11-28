<?php

declare(strict_types=1);

namespace Tests\CrisperCode\Diagnostics;

use CrisperCode\Diagnostics\BuildInfo;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class BuildInfoTest extends TestCase
{
    private const string REPO = 'https://example.test/owner/repo';

    private function build(
        string $version = '0.4.1',
        string $revision = 'abc1234',
        string $githubRepositoryUrl = self::REPO,
    ): BuildInfo {
        return new BuildInfo($version, $revision, 'production', $githubRepositoryUrl);
    }

    public function testAReleasedVersionLinksToItsGithubRelease(): void
    {
        $info = $this->build();

        self::assertSame(self::REPO . '/releases/tag/v0.4.1', $info->releaseUrl());
    }

    #[DataProvider('unreleasedVersions')]
    public function testOnlyASemverVersionEverBecomesALink(string $version): void
    {
        $info = $this->build(version: $version);

        self::assertNull($info->releaseUrl(), $version . ' must not produce a link');
    }

    /** @return array<string, array{string}> */
    public static function unreleasedVersions(): array
    {
        return [
            'the unbuilt default' => ['dev'],
            'empty' => [''],
            'a leading v' => ['v0.4.1'],
            'two components' => ['0.4'],
            'four components' => ['0.4.1.2'],
            'a suffix' => ['0.4.1-rc1'],
            'path traversal' => ['0.4.1/../../evil'],
            'a query string' => ['0.4.1?x=1'],
            'an absolute url' => ['https://evil.test'],
            'whitespace' => [' 0.4.1 '],
            // PCRE's $ would match before this newline.
            'a trailing newline' => ["0.4.1\n"],
        ];
    }

    public function testTheRevisionIsShortenedForDisplay(): void
    {
        $info = $this->build(revision: '983bda2f1e4c7a9b0d3e5f6a7b8c9d0e1f2a3b4c');

        self::assertSame('983bda2', $info->shortRevision());
    }

    public function testAnEmptyRevisionHasNothingToShow(): void
    {
        self::assertNull($this->build(version: '', revision: '')->shortRevision());
    }

    public function testFromEnvironmentReadsTheBuildArgsTheImageSets(): void
    {
        $original = ['APP_VERSION' => getenv('APP_VERSION'), 'APP_REVISION' => getenv('APP_REVISION')];
        putenv('APP_VERSION=1.2.3');
        putenv('APP_REVISION=983bda2f1e4c7a9b0d3e5f6a7b8c9d0e1f2a3b4c');

        try {
            $info = BuildInfo::fromEnvironment('production', self::REPO);
        } finally {
            foreach ($original as $name => $value) {
                putenv($value === false ? $name : $name . '=' . $value);
            }
        }

        self::assertSame('1.2.3', $info->version);
        self::assertSame('983bda2', $info->shortRevision());
        self::assertSame('production', $info->environment);
        self::assertSame(self::REPO, $info->githubRepositoryUrl);
    }

    public function testWhitespaceAroundTheBuildArgsIsIgnored(): void
    {
        $original = ['APP_VERSION' => getenv('APP_VERSION'), 'APP_REVISION' => getenv('APP_REVISION')];
        putenv("APP_VERSION=1.2.3\n");
        putenv('APP_REVISION= ');

        try {
            $info = BuildInfo::fromEnvironment('production', self::REPO);
        } finally {
            foreach ($original as $name => $value) {
                putenv($value === false ? $name : $name . '=' . $value);
            }
        }

        self::assertSame('1.2.3', $info->version);
        self::assertNull($info->shortRevision());
    }

    public function testATrailingSlashOnTheRepositoryUrlIsTolerated(): void
    {
        $info = $this->build(githubRepositoryUrl: self::REPO . '/');

        self::assertSame(self::REPO . '/releases/tag/v0.4.1', $info->releaseUrl());
    }

    public function testAReleasedBuildIsNamedByItsVersion(): void
    {
        $info = $this->build();

        self::assertSame('app@0.4.1', $info->release('app'));
    }

    public function testAnUnreleasedBuildIsNamedByItsFullRevision(): void
    {
        $info = $this->build(version: 'dev', revision: '983bda2f1e4c7a9b0d3e5f6a7b8c9d0e1f2a3b4c');

        self::assertSame('app@983bda2f1e4c7a9b0d3e5f6a7b8c9d0e1f2a3b4c', $info->release('app'));
    }

    public function testABuildWithNeitherVersionNorRevisionHasNoRelease(): void
    {
        $info = $this->build(version: 'dev', revision: '');

        self::assertNull($info->release('app'));
    }
}
