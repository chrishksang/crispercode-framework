<?php

declare(strict_types=1);

namespace Tests\CrisperCode\Sentry;

use CrisperCode\Sentry\SentryConfig;
use CrisperCode\Sentry\SentrySetup;
use Monolog\Level;
use Monolog\Logger;
use Monolog\LogRecord;
use PHPUnit\Framework\TestCase;
use Sentry\Monolog\ExceptionToSentryIssueHandler;
use Sentry\Monolog\LogsHandler;

class SentrySetupTest extends TestCase
{
    private const string DSN = 'https://key@example.ingest.de.sentry.io/1';

    public function testInitDoesNothingWithoutADsn(): void
    {
        self::assertFalse(SentrySetup::init(new SentryConfig(), 'production', 'app@1.2.3'));
    }

    public function testNoHandlersArePushedWithoutADsn(): void
    {
        $logger = new Logger('test');

        SentrySetup::pushLogHandlers($logger, new SentryConfig());

        self::assertSame([], $logger->getHandlers());
    }

    public function testExceptionsAndLogsEachGetAHandler(): void
    {
        $logger = new Logger('test');

        SentrySetup::pushLogHandlers($logger, new SentryConfig(dsn: self::DSN));

        self::assertSame(
            [LogsHandler::class, ExceptionToSentryIssueHandler::class],
            array_map(get_class(...), $logger->getHandlers())
        );
    }

    public function testTheHandlerLevelsCanBeRaised(): void
    {
        $logger = new Logger('test');

        SentrySetup::pushLogHandlers(
            $logger,
            new SentryConfig(dsn: self::DSN),
            Level::Error,
            Level::Warning,
        );

        [$logs, $issues] = $logger->getHandlers();

        self::assertFalse($logs->isHandling(new LogRecord(new \DateTimeImmutable(), 'test', Level::Info, 'm')));
        self::assertTrue($logs->isHandling(new LogRecord(new \DateTimeImmutable(), 'test', Level::Warning, 'm')));
        self::assertFalse($issues->isHandling(new LogRecord(new \DateTimeImmutable(), 'test', Level::Warning, 'm')));
    }

    public function testLogsCanBeTurnedOffOnTheirOwn(): void
    {
        $logger = new Logger('test');

        SentrySetup::pushLogHandlers($logger, new SentryConfig(dsn: self::DSN, enableLogs: false));

        self::assertSame(
            [ExceptionToSentryIssueHandler::class],
            array_map(get_class(...), $logger->getHandlers())
        );
    }
}
