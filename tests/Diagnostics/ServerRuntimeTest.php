<?php

declare(strict_types=1);

namespace Tests\CrisperCode\Diagnostics;

use CrisperCode\Diagnostics\ServerRuntime;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ServerRuntimeTest extends TestCase
{
    private const string VERSION_LINE = "FrankenPHP v1.2.3 PHP 7.8.9 Caddy v4.5.6 h1:fixturehash=\n";

    /** The loaded frankenphp module outranks the line, so its fallback is only checked without it. */
    public function testBothVersionsAreReadOffTheBakedLine(): void
    {
        $runtime = ServerRuntime::fromVersionLine(self::VERSION_LINE);

        self::assertSame('4.5.6', $runtime->caddyVersion);
        if (!extension_loaded('frankenphp')) {
            self::assertSame('1.2.3', $runtime->frankenphpVersion);
        }
    }

    #[DataProvider('unusableVersionLines')]
    public function testAnUnusableVersionLineLeavesBothVersionsUnknown(?string $line): void
    {
        $runtime = ServerRuntime::fromVersionLine($line);

        self::assertNull($runtime->caddyVersion);
        if (!extension_loaded('frankenphp')) {
            self::assertNull($runtime->frankenphpVersion);
        }
    }

    /** @return array<string, array{?string}> */
    public static function unusableVersionLines(): array
    {
        return [
            'no file' => [null],
            'empty file' => [''],
            'whitespace only' => ["  \n"],
            'an unrelated line' => ['some other program 1.0'],
            'the names without versions' => ['FrankenPHP PHP Caddy'],
        ];
    }

    public function testEachVersionIsReadIndependentlyOfTheOther(): void
    {
        $frankenOnly = ServerRuntime::fromVersionLine('FrankenPHP v1.2.3');
        self::assertNull($frankenOnly->caddyVersion);
        if (!extension_loaded('frankenphp')) {
            self::assertSame('1.2.3', $frankenOnly->frankenphpVersion);
        }

        $caddyOnly = ServerRuntime::fromVersionLine('Caddy v4.5.6');
        self::assertSame('4.5.6', $caddyOnly->caddyVersion);
        if (!extension_loaded('frankenphp')) {
            self::assertNull($caddyOnly->frankenphpVersion);
        }
    }

    public function testFromEnvironmentReadsTheGivenVersionFile(): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'version');
        file_put_contents($file, self::VERSION_LINE);

        try {
            $runtime = ServerRuntime::fromEnvironment($file);
        } finally {
            unlink($file);
        }

        self::assertSame('4.5.6', $runtime->caddyVersion);
    }

    public function testAMissingVersionFileLeavesCaddyUnknown(): void
    {
        self::assertNull(ServerRuntime::fromEnvironment(__DIR__ . '/no-such-version-file')->caddyVersion);
    }

    public function testTheInterpreterFactsDescribeTheRunningProcess(): void
    {
        $runtime = ServerRuntime::fromVersionLine(null);

        self::assertSame(PHP_VERSION, $runtime->phpVersion);
        self::assertSame(PHP_SAPI, $runtime->sapi);
        self::assertSame(ini_get('memory_limit'), $runtime->limits['memory_limit']);
        self::assertSame(ini_get('max_execution_time'), $runtime->limits['max_execution_time']);
        self::assertSame(date_default_timezone_get(), $runtime->timezone);
    }

    public function testExtensionsAreListedByNameWithVersionsSorted(): void
    {
        $extensions = ServerRuntime::fromVersionLine(null)->extensions;

        self::assertArrayHasKey('Core', $extensions);
        self::assertArrayHasKey('json', $extensions);

        $names = array_keys($extensions);
        $sorted = $names;
        sort($sorted, SORT_FLAG_CASE | SORT_STRING);
        self::assertSame($sorted, $names);
    }

    public function testTheLoadedExtensionOutranksTheBakedLine(): void
    {
        if (!extension_loaded('frankenphp')) {
            self::markTestSkipped('The frankenphp extension loads only under the FrankenPHP SAPI.');
        }

        $runtime = ServerRuntime::fromVersionLine('FrankenPHP v0.0.0 Caddy v4.5.6');

        self::assertSame(ltrim((string) phpversion('frankenphp'), 'v'), $runtime->frankenphpVersion);
    }
}
