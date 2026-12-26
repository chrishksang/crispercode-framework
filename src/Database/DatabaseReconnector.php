<?php

declare(strict_types=1);

namespace CrisperCode\Database;

use Closure;
use MeekroDB;
use MeekroDBException;
use PDO;
use Psr\Log\LoggerInterface;

/**
 * Drops a worker's database connection between requests when a query found it lost or it has
 * gone MAX_IDLE_SECONDS without a successful query. MeekroDB connects again on the next query.
 *
 * Call beforeRequest() only between requests. Within a request a failed query is not retried
 * and the connection is kept, so a transaction never continues on a new connection.
 *
 * MeekroDB's own reconnect_after cannot stand in: lowered, it reconnects in the middle of a
 * request.
 */
final class DatabaseReconnector
{
    /**
     * MySQL/MariaDB only: 2006 server has gone away, 2013 lost connection during query,
     * 2055 lost connection at a named stage, 4031 disconnected for inactivity,
     * 1053 server shutdown in progress, 1927 connection was killed.
     */
    private const array CONNECTION_LOST_CODES = [2006, 2013, 2055, 4031, 1053, 1927];

    /** Seconds without a successful query after which the connection is replaced. */
    private const int MAX_IDLE_SECONDS = 5;

    private bool $lost = false;

    private ?float $lastSuccessAt = null;

    /** @var Closure(): float */
    private readonly Closure $clock;

    /**
     * @param (Closure(): float)|null $clock Monotonic seconds; hrtime() when null.
     */
    public function __construct(
        private readonly MeekroDB $db,
        private readonly LoggerInterface $logger,
        ?Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): float => hrtime(true) / 1e9;

        // Returns nothing, so MeekroDB still throws the exception.
        $this->db->addHook('run_failed', function (array $args): void {
            $exception = $args['exception'] ?? null;
            if (
                $this->lost
                || !$exception instanceof MeekroDBException
                || !in_array($exception->getCode(), self::CONNECTION_LOST_CODES, true)
            ) {
                return;
            }

            // Only a flag is kept: the exception holds the failed query's parameters.
            $this->lost = true;
            $this->logger->warning('Database connection was lost; it is replaced before the next request', [
                'code' => $exception->getCode(),
                'message' => $exception->getMessage(),
            ]);
        });

        // Successes only: a connection that fails every query must still go idle. Not MeekroDB's
        // last_query_at, which is the wall clock, read before the query runs.
        $this->db->addHook('run_success', function (): void {
            $this->lastSuccessAt = ($this->clock)();
        });
    }

    /**
     * Call only between requests: a transaction open on the connection ends with it.
     */
    public function beforeRequest(): void
    {
        if (!$this->dropLostConnection()) {
            $this->dropIdleConnection();
        }
    }

    /**
     * Drops the connection if a query found it lost. Within a request, call it only to retry a
     * single read outside any transaction, as a liveness probe does.
     *
     * @return bool Whether a connection was dropped.
     */
    public function dropLostConnection(): bool
    {
        if (!$this->lost) {
            return false;
        }

        $this->drop();

        return true;
    }

    private function dropIdleConnection(): void
    {
        if ($this->lastSuccessAt === null || !$this->db->internal_pdo instanceof PDO) {
            return;
        }

        $idleSeconds = ($this->clock)() - $this->lastSuccessAt;
        if ($idleSeconds < self::MAX_IDLE_SECONDS) {
            return;
        }

        // An in-memory SQLite database lives and dies with its connection.
        if (str_contains((string) $this->db->dsn, ':memory:')) {
            return;
        }

        // First, or a logger that throws would stop every later request on this thread here.
        $this->drop();
        $this->logger->debug('Database connection was idle; the next query opens a new one', [
            'idle_seconds' => $idleSeconds,
        ]);
    }

    private function drop(): void
    {
        $this->lost = false;
        $this->db->disconnect();
        // MeekroDB before 3.2.1 keeps its transaction depth across disconnect().
        $this->db->nested_transactions_count = 0;
    }
}
