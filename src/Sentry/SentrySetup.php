<?php

declare(strict_types=1);

namespace CrisperCode\Sentry;

use Monolog\Level;
use Monolog\Logger;
use Sentry\Monolog\ExceptionToSentryIssueHandler;
use Sentry\Monolog\LogsHandler;
use Sentry\State\HubInterface;

/** The two pieces of wiring every app repeats in its bootstrap. */
final class SentrySetup
{
    /**
     * Initialises the SDK when a DSN is configured. Never throws: a malformed
     * DSN must leave the app serving traffic without reporting.
     *
     * \Sentry\init() replaces the global hub, so call this before anything
     * resolves a HubInterface.
     */
    public static function init(SentryConfig $config, string $environment, ?string $release): bool
    {
        if (!$config->enabled()) {
            return false;
        }

        try {
            \Sentry\init($config->toOptions($environment, $release));
        } catch (\Throwable $e) {
            error_log('Sentry initialisation failed, continuing without it: ' . $e->getMessage());

            return false;
        }

        return true;
    }

    /**
     * Sends logged exceptions to Sentry as issues and, when enabled, other
     * records to Sentry logs. Both handlers bubble, so existing handlers
     * still receive everything.
     *
     * Log records are buffered: a long-lived worker must call \Sentry\flush()
     * after each request or job, or they wait until the process exits.
     */
    public static function pushLogHandlers(
        Logger $logger,
        SentryConfig $config,
        HubInterface $hub,
        Level $issueLevel = Level::Warning,
        Level $logLevel = Level::Info,
    ): void {
        if (!$config->enabled()) {
            return;
        }

        $logger->pushHandler(new ExceptionToSentryIssueHandler($hub, $issueLevel));

        if ($config->enableLogs) {
            $logger->pushHandler(new LogsHandler($logLevel));
        }
    }
}
