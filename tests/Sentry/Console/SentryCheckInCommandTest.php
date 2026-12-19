<?php

declare(strict_types=1);

namespace Tests\CrisperCode\Sentry\Console;

use CrisperCode\Sentry\Console\SentryCheckInCommand;
use CrisperCode\Sentry\SentryConfig;
use PHPUnit\Framework\TestCase;
use Tests\CrisperCode\Support\RecordingTransport;
use Sentry\CheckIn;
use Sentry\ClientBuilder;
use Sentry\MonitorConfig;
use Sentry\MonitorSchedule;
use Sentry\SentrySdk;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

class SentryCheckInCommandTest extends TestCase
{
    private const string DSN = 'https://key@example.ingest.de.sentry.io/1';

    private const string MONITOR = 'nightly-backup';

    private RecordingTransport $transport;

    protected function setUp(): void
    {
        $this->transport = new RecordingTransport();
        putenv('COLUMNS=200');
    }

    protected function tearDown(): void
    {
        putenv('COLUMNS');
        // Back to the uninitialised SDK, so no other test reports through this client.
        SentrySdk::init();
    }

    /** @param bool $initialised false leaves the SDK as an unconfigured host has it */
    private function tester(?SentryConfig $config = null, bool $initialised = true): CommandTester
    {
        $transport = $this->transport;

        SentrySdk::init($initialised
            ? ClientBuilder::create(['dsn' => self::DSN, 'default_integrations' => false])
                ->setTransport($transport)
                ->getClient()
            : null);

        return new CommandTester(new SentryCheckInCommand(
            $config ?? new SentryConfig(dsn: self::DSN),
            [self::MONITOR => new MonitorConfig(
                schedule: MonitorSchedule::crontab('15 3 * * *'),
                maxRuntime: 20,
                timezone: 'Europe/London',
            )],
        ));
    }

    private function checkIn(): CheckIn
    {
        self::assertCount(1, $this->transport->sent, 'expected exactly one check-in to have been sent');
        $checkIn = $this->transport->sent[0]->getCheckIn();
        self::assertInstanceOf(CheckIn::class, $checkIn);

        return $checkIn;
    }

    public function testSendsAnInProgressCheckIn(): void
    {
        $tester = $this->tester();

        self::assertSame(Command::SUCCESS, $tester->execute([
            'slug' => self::MONITOR,
            '--status' => 'in_progress',
        ]));

        $checkIn = $this->checkIn();
        self::assertSame(self::MONITOR, $checkIn->getMonitorSlug());
        self::assertSame('in_progress', (string) $checkIn->getStatus());
    }

    public function testTheCheckInCarriesTheMonitorConfig(): void
    {
        $this->tester()->execute(['slug' => self::MONITOR, '--status' => 'in_progress']);

        $config = $this->checkIn()->getMonitorConfig();

        self::assertNotNull($config);
        self::assertSame('15 3 * * *', $config->getSchedule()->getValue());
        self::assertSame('Europe/London', $config->getTimezone());
    }

    public function testPrintsOnlyTheCheckInIdOnStdout(): void
    {
        $tester = $this->tester();
        // Separated as a real terminal separates them - the command writes its
        // diagnostics to stderr precisely so stdout stays capturable.
        $tester->execute(
            ['slug' => self::MONITOR, '--status' => 'in_progress'],
            ['capture_stderr_separately' => true]
        );

        self::assertSame($this->checkIn()->getId(), trim($tester->getDisplay()));
    }

    public function testClosesAnExistingCheckInById(): void
    {
        $tester = $this->tester();

        self::assertSame(Command::SUCCESS, $tester->execute([
            'slug' => self::MONITOR,
            '--status' => 'ok',
            '--check-in-id' => 'e23e8bef9f264dafb473eb1f0e126dd2',
            '--duration' => '92.5',
        ]));

        $checkIn = $this->checkIn();
        self::assertSame('e23e8bef9f264dafb473eb1f0e126dd2', $checkIn->getId());
        self::assertSame('ok', (string) $checkIn->getStatus());
        self::assertSame(92.5, $checkIn->getDuration());
    }

    public function testAnEmptyCheckInIdStartsAFreshCheckIn(): void
    {
        $this->tester()->execute(['slug' => self::MONITOR, '--status' => 'ok', '--check-in-id' => '']);

        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $this->checkIn()->getId());
    }

    public function testReportsAFailedRun(): void
    {
        $this->tester()->execute(['slug' => self::MONITOR, '--status' => 'error']);

        self::assertSame('error', (string) $this->checkIn()->getStatus());
    }

    public function testAnUnconfiguredHostSucceedsSilently(): void
    {
        $tester = $this->tester(new SentryConfig(), initialised: false);

        self::assertSame(Command::SUCCESS, $tester->execute(
            ['slug' => self::MONITOR, '--status' => 'in_progress'],
            ['capture_stderr_separately' => true]
        ));

        // Empty stdout, so the caller captures an empty id rather than a
        // sentence, and says so on stderr where it cannot corrupt that.
        self::assertSame('', trim($tester->getDisplay()));
        self::assertStringContainsString('not configured', $tester->getErrorOutput());
        self::assertSame([], $this->transport->sent);
    }

    /** @return list<array{array<string, string>}> */
    public static function badArguments(): array
    {
        return [
            [['slug' => 'nightly-typo', '--status' => 'ok']],
            [['slug' => self::MONITOR, '--status' => 'finished']],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badArguments')]
    public function testRejectsArgumentsItDoesNotRecognise(array $arguments): void
    {
        $tester = $this->tester();

        self::assertSame(Command::FAILURE, $tester->execute($arguments));
        self::assertSame([], $this->transport->sent);
    }
}
