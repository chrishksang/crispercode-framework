<?php

declare(strict_types=1);

namespace Tests\CrisperCode\Sentry;

use CrisperCode\Sentry\SentryConfig;
use CrisperCode\Sentry\SentrySetup;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Sentry\Monolog\ExceptionToSentryIssueHandler;
use Sentry\Monolog\LogsHandler;
use Sentry\State\Hub;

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

        SentrySetup::pushLogHandlers($logger, new SentryConfig(), new Hub());

        self::assertSame([], $logger->getHandlers());
    }

    public function testExceptionsAndLogsEachGetAHandler(): void
    {
        $logger = new Logger('test');

        SentrySetup::pushLogHandlers($logger, new SentryConfig(dsn: self::DSN), new Hub());

        self::assertSame(
            [LogsHandler::class, ExceptionToSentryIssueHandler::class],
            array_map(get_class(...), $logger->getHandlers())
        );
    }

    public function testLogsCanBeTurnedOffOnTheirOwn(): void
    {
        $logger = new Logger('test');

        SentrySetup::pushLogHandlers($logger, new SentryConfig(dsn: self::DSN, enableLogs: false), new Hub());

        self::assertSame(
            [ExceptionToSentryIssueHandler::class],
            array_map(get_class(...), $logger->getHandlers())
        );
    }
}
