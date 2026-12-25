<?php

declare(strict_types=1);

namespace CrisperCode\EntityManager;

use CrisperCode\Attribute\EntityManagerAttribute;
use CrisperCode\Entity\QueueJob;
use CrisperCode\EntityFactory;
use MeekroDB;
use Psr\Log\LoggerInterface;

/**
 * Entity manager for queue jobs.
 *
 * @package CrisperCode\EntityManager
 */
#[EntityManagerAttribute(entityClass: QueueJob::class)]
class QueueJobManager extends EntityManagerBase
{
    public function __construct(
        MeekroDB $db,
        EntityFactory $entityFactory,
        private LoggerInterface $logger
    ) {
        parent::__construct($db, $entityFactory);
    }

    /**
     * Caps lost claim races per call, so a crowd of workers cannot keep one spinning.
     */
    private const CLAIM_ATTEMPTS = 6;

    /**
     * Atomically claim the next available job from a queue.
     *
     * A timed-out job goes ahead of pending ones only if its priority is
     * higher. One that timed out on its last attempt is marked failed.
     *
     * No transaction, on purpose: polling inside one takes a write lock even when
     * the queue is empty, blocking all other SQLite writers.
     *
     * @param string $queue Queue name
     * @param int $timeout Reservation timeout in seconds
     * @return QueueJob|null Claimed job or null if queue is empty
     */
    public function claimNextJob(string $queue, int $timeout = 60): ?QueueJob
    {
        for ($attempt = 0; $attempt < self::CLAIM_ATTEMPTS; $attempt++) {
            $timeoutCutoff = date('Y-m-d H:i:s', time() - $timeout);
            $timedOut = $this->findTimedOut($queue, $timeoutCutoff);

            $now = date('Y-m-d H:i:s');
            $pending = $this->findPending($queue, $now);

            if ($timedOut !== null && ($pending === null || (int) $timedOut['priority'] > (int) $pending['priority'])) {
                $job = $this->reserveTimedOut($timedOut, $now, $timeoutCutoff);
            } elseif ($pending !== null) {
                $job = $this->reservePending($pending, $now);
            } else {
                return null;
            }

            if ($job !== null) {
                return $job;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findPending(string $queue, string $now): ?array
    {
        return $this->db->queryFirstRow(
            "SELECT * FROM queue_jobs
            WHERE queue = %s
            AND status = %s
            AND available_at <= %s
            ORDER BY priority DESC, id ASC
            LIMIT 1",
            $queue,
            QueueJob::STATUS_PENDING,
            $now
        );
    }

    /**
     * The best timed-out job with attempts left. Fails the exhausted ones ahead of it.
     *
     * @return array<string, mixed>|null
     */
    private function findTimedOut(string $queue, string $timeoutCutoff): ?array
    {
        // Exhausted rows the UPDATE missed: a stale snapshot in a caller's transaction
        // can keep returning them. The 0 matches no id and keeps the list non-empty.
        $skip = [0];

        while (true) {
            $row = $this->db->queryFirstRow(
                "SELECT * FROM queue_jobs
                WHERE queue = %s
                AND status = %s
                AND reserved_at <= %s
                AND id NOT IN %li
                ORDER BY priority DESC, reserved_at ASC, id ASC
                LIMIT 1",
                $queue,
                QueueJob::STATUS_PROCESSING,
                $timeoutCutoff,
                $skip
            );

            if ($row === null || (int) $row['attempts'] < (int) $row['max_attempts']) {
                return $row;
            }

            if (!$this->failTimedOut($row, $timeoutCutoff)) {
                $skip[] = (int) $row['id'];
            }
        }
    }

    /**
     * Move a pending row to processing, or report that someone else did.
     *
     * @param array<string, mixed> $row The row as SELECTed.
     * @return QueueJob|null The claimed job, or null if the race was lost.
     */
    private function reservePending(array $row, string $now): ?QueueJob
    {
        $this->db->query(
            "UPDATE queue_jobs
            SET status = %s, reserved_at = %s, attempts = attempts + 1
            WHERE id = %i AND status = %s AND attempts = %i",
            QueueJob::STATUS_PROCESSING,
            $now,
            (int) $row['id'],
            QueueJob::STATUS_PENDING,
            (int) $row['attempts']
        );

        // The WHERE clause is the whole claim: a second worker that SELECTed the
        // same row matches nothing, even if the first has given the job back.
        if ($this->db->affectedRows() !== 1) {
            return null;
        }

        return $this->hydrateReserved($row, $now);
    }

    /**
     * The staleness test is repeated in the UPDATE: the job may have been
     * finished or reserved again since the SELECT.
     *
     * @param array<string, mixed> $row
     * @return QueueJob|null Null if the race was lost.
     */
    private function reserveTimedOut(array $row, string $now, string $timeoutCutoff): ?QueueJob
    {
        $this->db->query(
            "UPDATE queue_jobs
            SET reserved_at = %s, attempts = attempts + 1
            WHERE id = %i
            AND status = %s
            AND attempts = %i
            AND reserved_at <= %s",
            $now,
            (int) $row['id'],
            QueueJob::STATUS_PROCESSING,
            (int) $row['attempts'],
            $timeoutCutoff
        );

        if ($this->db->affectedRows() !== 1) {
            return null;
        }

        return $this->hydrateReserved($row, $now);
    }

    /**
     * @param array<string, mixed> $row
     * @return bool False if the job was finished or reserved again since the SELECT.
     */
    private function failTimedOut(array $row, string $timeoutCutoff): bool
    {
        $error = 'Worker stopped responding on the final attempt';

        $this->db->query(
            "UPDATE queue_jobs
            SET status = %s, failed_at = %s, error = %s
            WHERE id = %i
            AND status = %s
            AND reserved_at <= %s",
            QueueJob::STATUS_FAILED,
            date('Y-m-d H:i:s'),
            $error,
            (int) $row['id'],
            QueueJob::STATUS_PROCESSING,
            $timeoutCutoff
        );

        if ($this->db->affectedRows() !== 1) {
            return false;
        }

        // Same message and context keys as WorkCommand, so that one alert covers both.
        $this->logger->error('Job failed', [
            'job_id' => (string) $row['id'],
            'handler' => $row['handler'],
            'error' => $error,
            'attempts' => (int) $row['attempts'],
        ]);

        return true;
    }

    /**
     * Build the entity for a row this process has just reserved.
     *
     * From the row plus exactly what the UPDATE did, rather than re-reading
     * it: the reservation is ours, so nothing else is going to change the row,
     * and hydrating from the row as SELECTed would hand the caller a job whose
     * status and attempt count the database disagrees with.
     *
     * @param array<string, mixed> $row The row as SELECTed.
     */
    private function hydrateReserved(array $row, string $now): QueueJob
    {
        $row['status'] = QueueJob::STATUS_PROCESSING;
        $row['reserved_at'] = $now;
        $row['attempts'] = (int) $row['attempts'] + 1;

        /** @var QueueJob $job */
        $job = $this->entityFactory->create(QueueJob::class, $row);

        return $job;
    }

    /**
     * Mark a job as successfully completed.
     *
     * Also accepts a job marked failed: its last attempt can time out while the
     * worker is still running.
     *
     * @return bool False if this attempt no longer holds the job.
     */
    public function markCompleted(QueueJob $job): bool
    {
        $completedAt = date('Y-m-d H:i:s');

        $held = $this->updateHeld($job, [
            'status' => QueueJob::STATUS_COMPLETED,
            'completed_at' => $completedAt,
            'failed_at' => null,
            'error' => null,
        ], [QueueJob::STATUS_PROCESSING, QueueJob::STATUS_FAILED]);

        if ($held) {
            $job->status = QueueJob::STATUS_COMPLETED;
            $job->completedAt = $completedAt;
            $job->failedAt = null;
            $job->error = null;
        }

        return $held;
    }

    /**
     * Mark a job as failed.
     *
     * If max attempts not exceeded, returns to pending for retry.
     * Otherwise marks as permanently failed.
     *
     * @return bool False if this attempt no longer holds the job.
     */
    public function markFailed(QueueJob $job, string $error): bool
    {
        if ($job->attempts < $job->maxAttempts) {
            // Exponential backoff: 2^attempts minutes
            return $this->returnToPending($job, pow(2, $job->attempts) * 60, $error);
        }

        $failedAt = date('Y-m-d H:i:s');

        $held = $this->updateHeld($job, [
            'status' => QueueJob::STATUS_FAILED,
            'failed_at' => $failedAt,
            'error' => $error,
        ]);

        if ($held) {
            $job->status = QueueJob::STATUS_FAILED;
            $job->failedAt = $failedAt;
            $job->error = $error;
        }

        return $held;
    }

    /**
     * Release a job back to the queue for retry.
     *
     * @return bool False if this attempt no longer holds the job.
     */
    public function releaseJob(QueueJob $job, int $delay = 0): bool
    {
        return $this->returnToPending($job, $delay);
    }

    /**
     * @param string|null $error Null keeps the error of an earlier attempt.
     */
    private function returnToPending(QueueJob $job, int $delay, ?string $error = null): bool
    {
        $availableAt = date('Y-m-d H:i:s', time() + $delay);
        $changes = [
            'status' => QueueJob::STATUS_PENDING,
            'reserved_at' => null,
            'available_at' => $availableAt,
        ];
        if ($error !== null) {
            $changes['error'] = $error;
        }

        $held = $this->updateHeld($job, $changes);

        if ($held) {
            $job->status = QueueJob::STATUS_PENDING;
            $job->reservedAt = null;
            $job->availableAt = $availableAt;
            $job->error = $error ?? $job->error;
        }

        return $held;
    }

    /**
     * Every claim adds an attempt, so id and attempts identify one reservation.
     *
     * $changes must move the job out of $statuses: MariaDB does not count a
     * matched row whose values stay the same.
     *
     * @param array<string, string|null> $changes
     * @param list<string> $statuses
     */
    private function updateHeld(
        QueueJob $job,
        array $changes,
        array $statuses = [QueueJob::STATUS_PROCESSING]
    ): bool {
        $this->db->update(
            'queue_jobs',
            $changes,
            'id = %i AND attempts = %i AND status IN %ls',
            $job->id,
            $job->attempts,
            $statuses
        );

        return $this->db->affectedRows() === 1;
    }

    /**
     * Get statistics for a specific queue.
     */
    public function getStats(string $queue): array
    {
        $stats = $this->db->queryFirstRow(
            "SELECT 
                SUM(CASE WHEN status = %s THEN 1 ELSE 0 END) as pending,
                SUM(CASE WHEN status = %s THEN 1 ELSE 0 END) as processing,
                SUM(CASE WHEN status = %s THEN 1 ELSE 0 END) as completed,
                SUM(CASE WHEN status = %s THEN 1 ELSE 0 END) as failed
            FROM queue_jobs
            WHERE queue = %s",
            QueueJob::STATUS_PENDING,
            QueueJob::STATUS_PROCESSING,
            QueueJob::STATUS_COMPLETED,
            QueueJob::STATUS_FAILED,
            $queue
        );

        return [
            'pending' => (int) $stats['pending'],
            'processing' => (int) $stats['processing'],
            'completed' => (int) $stats['completed'],
            'failed' => (int) $stats['failed'],
        ];
    }

    /**
     * Prune old completed and failed jobs.
     *
     * @param int $olderThanSeconds Only prune jobs older than this
     * @return int Number of jobs deleted
     */
    public function pruneOldJobs(int $olderThanSeconds): int
    {
        $cutoffDate = date('Y-m-d H:i:s', time() - $olderThanSeconds);

        $this->db->delete(
            'queue_jobs',
            'status = %s AND completed_at < %s',
            QueueJob::STATUS_COMPLETED,
            $cutoffDate
        );

        $completedDeleted = $this->db->affectedRows();

        $this->db->delete(
            'queue_jobs',
            'status = %s AND failed_at < %s',
            QueueJob::STATUS_FAILED,
            $cutoffDate
        );

        $failedDeleted = $this->db->affectedRows();

        return $completedDeleted + $failedDeleted;
    }
}
