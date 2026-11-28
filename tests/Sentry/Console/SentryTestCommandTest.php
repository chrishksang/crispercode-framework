<?php

declare(strict_types=1);

namespace Tests\CrisperCode\Sentry\Console;

use CrisperCode\Sentry\Console\SentryTestCommand;
use CrisperCode\Sentry\SentryConfig;
use PHPUnit\Framework\TestCase;
use Sentry\ClientBuilder;
use Sentry\Event;
use Sentry\State\Hub;
use Sentry\State\HubInterface;
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;
use Sentry\Transport\TransportInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

class SentryTestCommandTest extends TestCase
{
    private const DSN = 'https://abc123secret@o1.ingest.de.sentry.io/4512';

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

    private function hub(bool $transportAccepts = true): HubInterface
    {
        $transport = new class ($this->sent, $transportAccepts) implements TransportInterface {
            /** @param list<Event> $sent */
            public function __construct(private array &$sent, private bool $accepts)
            {
            }

            public function send(Event $event): Result
            {
                $this->sent[] = $event;

                // A refused send returns no event, which is exactly how the
                // SDK reports "this did not reach Sentry": captureMessage()
                // then hands back a null event id.
                return $this->accepts
                    ? new Result(ResultStatus::success(), $event)
                    : new Result(ResultStatus::failed());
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

    private function tester(
        SentryConfig $config,
        ?HubInterface $hub = null,
        ?string $release = 'app@1.2.3',
        ?string $name = null,
    ): CommandTester {
        return new CommandTester(new SentryTestCommand($config, $hub ?? $this->hub(), 'production', $release, $name));
    }

    public function testReportsTheResolvedConfiguration(): void
    {
        $tester = $this->tester(new SentryConfig(dsn: self::DSN, tracesSampleRate: 0.25));

        self::assertSame(Command::SUCCESS, $tester->execute([]));

        $output = $tester->getDisplay();
        self::assertStringContainsString('o1.ingest.de.sentry.io/4512', $output);
        self::assertStringContainsString('production', $output);
        self::assertStringContainsString('app@1.2.3', $output);
        self::assertStringContainsString('0.25', $output);
    }

    public function testNeverPrintsTheDsnKey(): void
    {
        $tester = $this->tester(new SentryConfig(dsn: self::DSN));
        $tester->execute([]);

        self::assertStringNotContainsString('abc123secret', $tester->getDisplay());
    }

    public function testReportingAnUnconfiguredHostStillSucceeds(): void
    {
        $tester = $this->tester(new SentryConfig());

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertStringContainsString('not configured', $tester->getDisplay());
    }

    public function testSendsNothingUnlessAskedTo(): void
    {
        $this->tester(new SentryConfig(dsn: self::DSN))->execute([]);

        self::assertSame([], $this->sent);
    }

    public function testSendPublishesATestEventAndPrintsItsId(): void
    {
        $tester = $this->tester(new SentryConfig(dsn: self::DSN));

        self::assertSame(Command::SUCCESS, $tester->execute(['--send' => true]));
        self::assertCount(1, $this->sent);

        $eventId = (string) $this->sent[0]->getId();
        self::assertStringContainsString($eventId, $tester->getDisplay());
    }

    public function testTheTestEventIsLabelledAsOne(): void
    {
        $this->tester(new SentryConfig(dsn: self::DSN))->execute(['--send' => true]);

        self::assertStringContainsString('sentry:test', (string) $this->sent[0]->getMessage());
    }

    public function testSendFailsWhenTheEventIsNotAccepted(): void
    {
        $tester = $this->tester(new SentryConfig(dsn: self::DSN), $this->hub(transportAccepts: false));

        self::assertSame(Command::FAILURE, $tester->execute(['--send' => true]));
        self::assertStringContainsString('not accepted', $tester->getDisplay());
    }

    public function testSendFailsWhenThereIsNoDsnToSendTo(): void
    {
        $tester = $this->tester(new SentryConfig(), new Hub());

        self::assertSame(Command::FAILURE, $tester->execute(['--send' => true]));
        self::assertSame([], $this->sent);
    }

    public function testReportsABuildWithNoReleaseAsUntagged(): void
    {
        $tester = $this->tester(new SentryConfig(dsn: self::DSN), null, null);
        $tester->execute([]);

        self::assertStringContainsString('(none - untagged build)', $tester->getDisplay());
    }

    public function testTheCommandNameCanBeOverridden(): void
    {
        $this->tester(new SentryConfig(dsn: self::DSN), name: 'app:sentry:test')->execute(['--send' => true]);

        self::assertStringContainsString('app:sentry:test - test event', (string) $this->sent[0]->getMessage());
    }
}
