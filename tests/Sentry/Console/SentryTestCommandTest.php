<?php

declare(strict_types=1);

namespace Tests\CrisperCode\Sentry\Console;

use CrisperCode\Sentry\Console\SentryTestCommand;
use CrisperCode\Sentry\SentryConfig;
use PHPUnit\Framework\TestCase;
use Tests\CrisperCode\Support\RecordingTransport;
use Sentry\ClientBuilder;
use Sentry\SentrySdk;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

class SentryTestCommandTest extends TestCase
{
    private const string DSN = 'https://abc123secret@o1.ingest.de.sentry.io/4512';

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
    private function tester(
        SentryConfig $config,
        bool $transportAccepts = true,
        ?string $release = 'app@1.2.3',
        ?string $name = null,
        bool $initialised = true,
    ): CommandTester {
        $transport = $this->transport = new RecordingTransport($transportAccepts);

        SentrySdk::init($initialised
            ? ClientBuilder::create(['dsn' => self::DSN, 'default_integrations' => false])
                ->setTransport($transport)
                ->getClient()
            : null);

        return new CommandTester(new SentryTestCommand($config, 'production', $release, $name));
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

        self::assertSame([], $this->transport->sent);
    }

    public function testSendPublishesATestEventAndPrintsItsId(): void
    {
        $tester = $this->tester(new SentryConfig(dsn: self::DSN));

        self::assertSame(Command::SUCCESS, $tester->execute(['--send' => true]));
        self::assertCount(1, $this->transport->sent);

        $eventId = (string) $this->transport->sent[0]->getId();
        self::assertStringContainsString($eventId, $tester->getDisplay());
    }

    public function testTheTestEventIsLabelledAsOne(): void
    {
        $this->tester(new SentryConfig(dsn: self::DSN))->execute(['--send' => true]);

        self::assertStringContainsString('sentry:test', (string) $this->transport->sent[0]->getMessage());
    }

    public function testSendFailsWhenTheEventIsNotAccepted(): void
    {
        $tester = $this->tester(new SentryConfig(dsn: self::DSN), transportAccepts: false);

        self::assertSame(Command::FAILURE, $tester->execute(['--send' => true]));
        self::assertStringContainsString('not accepted', $tester->getDisplay());
    }

    public function testSendFailsWhenThereIsNoDsnToSendTo(): void
    {
        $tester = $this->tester(new SentryConfig(), initialised: false);

        self::assertSame(Command::FAILURE, $tester->execute(['--send' => true]));
        self::assertSame([], $this->transport->sent);
    }

    public function testReportsABuildWithNoReleaseAsUntagged(): void
    {
        $tester = $this->tester(new SentryConfig(dsn: self::DSN), release: null);
        $tester->execute([]);

        self::assertStringContainsString('(none - untagged build)', $tester->getDisplay());
    }

    public function testTheCommandNameCanBeOverridden(): void
    {
        $this->tester(new SentryConfig(dsn: self::DSN), name: 'app:sentry:test')->execute(['--send' => true]);

        self::assertStringContainsString('app:sentry:test - test event', (string) $this->transport->sent[0]->getMessage());
    }
}
