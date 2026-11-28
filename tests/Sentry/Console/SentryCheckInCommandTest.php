<?php

declare(strict_types=1);

namespace Tests\CrisperCode\Sentry\Console;

use CrisperCode\Sentry\Console\SentryCheckInCommand;
use CrisperCode\Sentry\SentryConfig;
use PHPUnit\Framework\TestCase;
use Sentry\CheckIn;
use Sentry\ClientBuilder;
use Sentry\Event;
use Sentry\MonitorConfig;
use Sentry\MonitorSchedule;
use Sentry\State\Hub;
use Sentry\State\HubInterface;
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;
use Sentry\Transport\TransportInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

class SentryCheckInCommandTest extends TestCase
{
    private const DSN = 'https://key@example.ingest.de.sentry.io/1';

    private const string MONITOR = 'nightly-backup';

    /** @var list<Event> */
    private array $sent = [];

    protected function setUp(): void
    {
        $this->sent = [];
        putenv('COLUMNS=200');
    }

    protected function tearDown(): void
    {
        putenv('COLUMNS');
    }

    private function hub(): HubInterface
    {
        $transport = new class ($this->sent) implements TransportInterface {
            /** @param list<Event> $sent */
            public function __construct(private array &$sent)
            {
            }

            public function send(Event $event): Result
            {
                $this->sent[] = $event;

                return new Result(ResultStatus::success(), $event);
            }

            public function close(?int $timeout = null): Result
            {
                return new Result(ResultStatus::success());
            }
        };

        return new Hub(
            ClientBuilder::create(['dsn' => self::DSN, 'default_integrations' => false])
                ->setTransport($transport)
                ->getClient()
        );
    }

    private function tester(?SentryConfig $config = null, ?HubInterface $hub = null): CommandTester
    {
        return new CommandTester(new SentryCheckInCommand(
            $config ?? new SentryConfig(dsn: self::DSN),
            $hub ?? $this->hub(),
            [self::MONITOR => new MonitorConfig(
                schedule: MonitorSchedule::crontab('15 3 * * *'),
                maxRuntime: 20,
                timezone: 'Europe/London',
            )],
        ));
    }

    private function checkIn(): CheckIn
    {
        self::assertCount(1, $this->sent, 'expected exactly one check-in to have been sent');
        $checkIn = $this->sent[0]->getCheckIn();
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

    public function testReportsAFailedRun(): void
    {
        $this->tester()->execute(['slug' => self::MONITOR, '--status' => 'error']);

        self::assertSame('error', (string) $this->checkIn()->getStatus());
    }

    public function testAnUnconfiguredHostSucceedsSilently(): void
    {
        $tester = $this->tester(new SentryConfig(), new Hub());

        self::assertSame(Command::SUCCESS, $tester->execute(
            ['slug' => self::MONITOR, '--status' => 'in_progress'],
            ['capture_stderr_separately' => true]
        ));

        // Empty stdout, so the caller captures an empty id rather than a
        // sentence, and says so on stderr where it cannot corrupt that.
        self::assertSame('', trim($tester->getDisplay()));
        self::assertStringContainsString('not configured', $tester->getErrorOutput());
        self::assertSame([], $this->sent);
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
        self::assertSame([], $this->sent);
    }
}
