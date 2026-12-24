<?php

declare(strict_types=1);

namespace CrisperCode\Database;

use Closure;
use MeekroDB;
use MeekroDBException;
use PDO;
use Psr\Log\LoggerInterface;

/**
 * Gives a long-lived process a new database connection when the one it holds cannot be trusted.
 *
 * Under FrankenPHP's worker mode each thread keeps one MeekroDB for every request it serves.
 * MeekroDB connects on the first query and keeps that PDO: once the server has closed it (a
 * restart, a KILL, wait_timeout) every query fails with "2006 MySQL server has gone away", and
 * MeekroDB itself only drops a connection after four idle hours (reconnect_after).
 *
 * The connection is only ever dropped between requests - beforeRequest(), which the app calls in
 * its worker loop before it handles each request - and MeekroDB connects again on the next query:
 *
 * - when a query on it failed because the connection is gone;
 * - when it has been idle for MAX_IDLE_SECONDS, dead or not, since nothing short of a query
 *   can tell.
 *
 * Within a request nothing changes: a failed query is not retried, its exception is thrown, and
 * the rest of the request stays on the dead connection. A transaction that lost its connection
 * therefore cannot carry on, half of it committed on a new one.
 *
 * What still fails, once per thread: the request in flight when the connection is lost, and the
 * first request of a thread that ran a query less than MAX_IDLE_SECONDS before it.
 *
 * A liveness probe is the one caller that may ask again within a request: when its query fails
 * it calls dropLostConnection() and, if that returns true, runs the query once more. That is safe
 * for a single read outside any transaction, and for nothing else. It replaces the connection of
 * the thread serving the probe, and of no other.
 */
final class DatabaseReconnector
{
    /**
     * MySQL/MariaDB error numbers that mean the connection is unusable:
     * 2006 server has gone away and 2013 lost connection during query (client side),
     * 1053 server shutdown in progress and 1927 connection was killed (server side).
     *
     * A connection that could not be opened (2002, 1045...) is not here: MeekroDB kept none.
     */
    private const array CONNECTION_LOST_CODES = [2006, 2013, 1053, 1927];

    /**
     * Seconds without a query after which the connection is replaced unasked: a thread then
     * meets a dead connection only if it ran a query this recently. Short, because a reconnect
     * costs under a millisecond.
     */
    private const int MAX_IDLE_SECONDS = 5;

    /**
     * What the driver said of the lost connection. The exception itself is not kept: it holds
     * the failed query's parameters, and would outlive the request they belong to.
     */
    private ?int $lostCode = null;

    private string $lostMessage = '';

    private ?float $lastQueryAt = null;

    /** @var Closure(): float */
    private readonly Closure $clock;

    /**
     * @param (Closure(): float)|null $clock Seconds on a clock that only runs forward; the
     *                                       system's monotonic clock when null.
     */
    public function __construct(
        private readonly MeekroDB $db,
        private readonly LoggerInterface $logger,
        ?Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): float => hrtime(true) / 1e9;

        // MeekroDB throws the exception unless a run_failed hook returns false.
        $this->db->addHook('run_failed', function (array $args): void {
            $exception = $args['exception'] ?? null;
            if ($exception instanceof MeekroDBException && self::isConnectionLost($exception)) {
                $this->lostCode = $exception->getCode();
                $this->lostMessage = $exception->getMessage();
            }
        });

        // Not MeekroDB's last_query_at: that is the wall clock, read before the query runs.
        $this->db->addHook('post_run', function (): void {
            $this->lastQueryAt = ($this->clock)();
        });
    }

    /**
     * Whether a query failed because its connection is gone, not because of the query.
     */
    private static function isConnectionLost(MeekroDBException $exception): bool
    {
        return in_array($exception->getCode(), self::CONNECTION_LOST_CODES, true);
    }

    /**
     * Drops a connection that is lost or has been idle too long. For the boundary between two
     * requests only: whatever transaction the connection had open ends with it.
     */
    public function beforeRequest(): void
    {
        if (!$this->dropLostConnection()) {
            $this->dropIdleConnection();
        }
    }

    /**
     * Drops the connection if a query has found it gone, so that the next query opens a new one.
     *
     * Call it only where no unit of work is open.
     *
     * @return bool Whether a connection was dropped.
     */
    public function dropLostConnection(): bool
    {
        if ($this->lostCode === null) {
            return false;
        }

        $this->logger->warning('Database connection was lost; the next query opens a new one', [
            'code' => $this->lostCode,
            'message' => $this->lostMessage,
        ]);
        $this->drop();

        return true;
    }

    private function dropIdleConnection(): void
    {
        if ($this->lastQueryAt === null || !$this->db->internal_pdo instanceof PDO) {
            return;
        }

        $idleSeconds = ($this->clock)() - $this->lastQueryAt;
        if ($idleSeconds < self::MAX_IDLE_SECONDS) {
            return;
        }

        // An in-memory SQLite database lives and dies with its connection.
        if (str_contains((string) $this->db->dsn, ':memory:')) {
            return;
        }

        // Routine on a quiet thread, so below the level production logs at.
        $this->logger->debug('Database connection was idle; the next query opens a new one', [
            'idle_seconds' => $idleSeconds,
        ]);
        $this->drop();
    }

    private function drop(): void
    {
        $this->lostCode = null;
        $this->lostMessage = '';
        $this->db->disconnect();
        // The depth is MeekroDB's own count; a new connection has no transaction open. MeekroDB's
        // disconnect() resets it too in 3.2.1, but not in 3.1.6, which ^3.1 also allows.
        $this->db->nested_transactions_count = 0;
    }
}
