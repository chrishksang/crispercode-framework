<?php

declare(strict_types=1);

namespace Tests\CrisperCode\Sentry;

use CrisperCode\Sentry\SentryConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SentryConfigTest extends TestCase
{
    /** @var array<string, string|false> */
    private array $originalEnv = [];

    protected function setUp(): void
    {
        foreach (['SENTRY_DSN', 'SENTRY_TRACES_SAMPLE_RATE', 'SENTRY_ENABLE_LOGS'] as $name) {
            $this->originalEnv[$name] = getenv($name);
            putenv($name);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->originalEnv as $name => $value) {
            if ($value === false) {
                putenv($name);
                continue;
            }
            putenv("{$name}={$value}");
        }
    }

    public function testAnAbsentDsnIsDisabled(): void
    {
        self::assertFalse((new SentryConfig())->enabled());
        self::assertFalse(SentryConfig::fromEnvironment()->enabled());
    }

    public function testADsnEnablesIt(): void
    {
        self::assertTrue((new SentryConfig(dsn: 'https://key@example.ingest.de.sentry.io/1'))->enabled());
    }

    public function testAWhitespaceOnlyDsnIsNotADsn(): void
    {
        self::assertFalse((new SentryConfig(dsn: "  \t "))->enabled());
    }

    public function testDefaultsToSamplingOneRequestInFive(): void
    {
        self::assertSame(0.2, (new SentryConfig())->tracesSampleRate);
        self::assertSame(0.2, SentryConfig::DEFAULT_TRACES_SAMPLE_RATE);
    }

    public function testDefaultsToSendingLogs(): void
    {
        self::assertTrue((new SentryConfig())->enableLogs);
    }

    /** @return list<array{float}> */
    public static function outOfRangeRates(): array
    {
        return [[-0.1], [1.1], [42.0]];
    }

    #[DataProvider('outOfRangeRates')]
    public function testDirectConstructionRejectsARateOutsideZeroToOne(float $rate): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new SentryConfig(tracesSampleRate: $rate);
    }

    public function testReadsTheDsnFromTheEnvironment(): void
    {
        putenv('SENTRY_DSN=https://key@example.ingest.de.sentry.io/1');

        $config = SentryConfig::fromEnvironment();

        self::assertTrue($config->enabled());
        self::assertSame('https://key@example.ingest.de.sentry.io/1', $config->dsn);
    }

    public function testTrimsThePaddingAnEnvFileAdds(): void
    {
        putenv("SENTRY_DSN=  https://key@example.ingest.de.sentry.io/1\n");

        self::assertSame('https://key@example.ingest.de.sentry.io/1', SentryConfig::fromEnvironment()->dsn);
    }

    public function testReadsTheSampleRateFromTheEnvironment(): void
    {
        putenv('SENTRY_TRACES_SAMPLE_RATE=0.25');

        self::assertSame(0.25, SentryConfig::fromEnvironment()->tracesSampleRate);
    }

    public function testFallsBackToTheDefaultRateForANonNumericValue(): void
    {
        putenv('SENTRY_TRACES_SAMPLE_RATE=half');

        self::assertSame(
            SentryConfig::DEFAULT_TRACES_SAMPLE_RATE,
            SentryConfig::fromEnvironment()->tracesSampleRate
        );
    }

    public function testAnAbsentRateIsTheDefaultRate(): void
    {
        self::assertSame(
            SentryConfig::DEFAULT_TRACES_SAMPLE_RATE,
            SentryConfig::fromEnvironment()->tracesSampleRate
        );
    }

    public function testSamplingDoesNotReachErrorReporting(): void
    {
        $options = (new SentryConfig(
            dsn: 'https://key@example.ingest.de.sentry.io/1',
            tracesSampleRate: 0.2,
        ))->toOptions('production', null);

        self::assertSame(0.2, $options['traces_sample_rate']);
        self::assertArrayNotHasKey('sample_rate', $options);
    }

    #[DataProvider('outOfRangeRates')]
    public function testClampsAnOutOfRangeEnvironmentRateInsteadOfThrowing(float $rate): void
    {
        putenv('SENTRY_TRACES_SAMPLE_RATE=' . $rate);

        $config = SentryConfig::fromEnvironment();

        self::assertGreaterThanOrEqual(0.0, $config->tracesSampleRate);
        self::assertLessThanOrEqual(1.0, $config->tracesSampleRate);
    }

    public function testLogsCanBeTurnedOffFromTheEnvironment(): void
    {
        putenv('SENTRY_ENABLE_LOGS=false');

        self::assertFalse(SentryConfig::fromEnvironment()->enableLogs);
    }

    public function testAnUnrecognisedLogsValueLeavesLogsOn(): void
    {
        putenv('SENTRY_ENABLE_LOGS=perhaps');

        self::assertTrue(SentryConfig::fromEnvironment()->enableLogs);
    }

    public function testOptionsCarryTheDsnRateLogsAndEnvironment(): void
    {
        $config = new SentryConfig(
            dsn: 'https://key@example.ingest.de.sentry.io/1',
            tracesSampleRate: 0.5,
            enableLogs: false,
        );

        $options = $config->toOptions('production', '1.2.3');

        self::assertSame('https://key@example.ingest.de.sentry.io/1', $options['dsn']);
        self::assertSame(0.5, $options['traces_sample_rate']);
        self::assertFalse($options['enable_logs']);
        self::assertSame('production', $options['environment']);
        self::assertSame('1.2.3', $options['release']);
    }

    public function testOptionsOmitTheReleaseEntirelyWhenThereIsNone(): void
    {
        $options = (new SentryConfig(dsn: 'https://key@example.ingest.de.sentry.io/1'))
            ->toOptions('development', null);

        self::assertArrayNotHasKey('release', $options);
    }

    public function testDescribesTheDsnWithoutItsKey(): void
    {
        $config = new SentryConfig(dsn: 'https://abc123secret@o1.ingest.de.sentry.io/4512');

        $description = $config->describeDsn();

        self::assertSame('o1.ingest.de.sentry.io/4512', $description);
        self::assertStringNotContainsString('abc123secret', $description);
    }

    public function testDescribesAnUnparseableDsnAsNothingRatherThanThrowing(): void
    {
        self::assertNull((new SentryConfig(dsn: 'not-a-dsn'))->describeDsn());
        self::assertNull((new SentryConfig())->describeDsn());
    }
}
