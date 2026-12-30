<?php

declare(strict_types=1);

namespace CrisperCode\Mcp;

use Mcp\Server\Exception\ToolNotFoundException;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;

/**
 * Passes on only the SDK's errors, without what the caller sent. An assistant naming a tool that it cannot use
 * is not one.
 *
 * @internal
 */
final class McpSdkLogger extends AbstractLogger
{
    private const ERROR_LEVELS = [LogLevel::ERROR, LogLevel::CRITICAL, LogLevel::ALERT, LogLevel::EMERGENCY];

    public function __construct(private readonly LoggerInterface $logger)
    {
    }

    /**
     * @param mixed $level
     * @param array<array-key, mixed> $context
     */
    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $exception = $context['exception'] ?? null;
        if (!in_array($level, self::ERROR_LEVELS, true) || $exception instanceof ToolNotFoundException) {
            return;
        }

        $this->logger->log(
            $level,
            'MCP: ' . $message,
            $exception instanceof \Throwable ? ['exception' => $exception] : []
        );
    }
}
