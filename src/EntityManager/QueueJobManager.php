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
     * Lost claim races allowed per call, so that a crowd of workers cannot
     * keep one of them spinning.
     */
    private const CLAIM_ATTEMPTS = 6;

    /**
     * Atomically claim the next available job from a queue.
     *
     * A timed-out job goes ahead of pending ones only if its priority is
     * higher. One that timed out on its last attempt is marked failed.
     *
     * Transaction-free on purpose: polling inside one takes a write lock even
     * when the queue is empty, which blocks every other writer to an SQLite file.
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
     * Find the best timed-out job that has attempts left, failing the
     * exhausted ones that come before it.
     *
     * @return array<string, mixed>|null
     */
    private function findTimedOut(string $queue, string $timeoutCutoff): ?array
    {
        // Exhausted rows that the UPDATE did not match: a caller's transaction
        // can go on SELECTing them. No id is 0, which keeps the list non-empty.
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
            WHERE id = %i AND status = %s",
            QueueJob::STATUS_PROCESSING,
            $now,
            (int) $row['id'],
            QueueJob::STATUS_PENDING
        );

        // `status = pending` in the WHERE clause is the whole claim: a second
        // worker that SELECTed the same row matches nothing and gets 0 here.
        if ($this->db->affectedRows() !== 1) {
            return null;
        }

        return $this->hydrateReserved($row, $now);
    }

    /**
     * Take over a timed-out reservation, or report that the race was lost.
     *
     * The staleness test is repeated in the UPDATE because the job may have
     * been finished or reserved again since the SELECT.
     *
     * @param array<string, mixed> $row The row as SELECTed.
     */
    private function reserveTimedOut(array $row, string $now, string $timeoutCutoff): ?QueueJob
    {
        $this->db->query(
            "UPDATE queue_jobs
            SET reserved_at = %s, attempts = attempts + 1
            WHERE id = %i
            AND status = %s
            AND reserved_at <= %s",
            $now,
            (int) $row['id'],
            QueueJob::STATUS_PROCESSING,
            $timeoutCutoff
        );

        if ($this->db->affectedRows() !== 1) {
            return null;
        }

        return $this->hydrateReserved($row, $now);
    }

    /**
     * Fail a job whose last attempt timed out, unless it has been finished or
     * reserved again since the SELECT.
     *
     * @param array<string, mixed> $row The row as SELECTed.
     * @return bool Whether this call failed the job.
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
     * Clears the failure too: a slow worker can finish a job that has already
     * been marked failed.
     */
    public function markCompleted(QueueJob $job): void
    {
        $job->status = QueueJob::STATUS_COMPLETED;
        $job->completedAt = date('Y-m-d H:i:s');
        $job->failedAt = null;
        $job->error = null;
        $job->save();
    }

    /**
     * Mark a job as failed.
     *
     * If max attempts not exceeded, returns to pending for retry.
     * Otherwise marks as permanently failed.
     */
    public function markFailed(QueueJob $job, string $error): void
    {
        $job->error = $error;

        if ($job->attempts >= $job->maxAttempts) {
            // Permanently failed
            $job->status = QueueJob::STATUS_FAILED;
            $job->failedAt = date('Y-m-d H:i:s');
        } else {
            // Retry - return to pending
            $job->status = QueueJob::STATUS_PENDING;
            $job->reservedAt = null;
            // Exponential backoff: 2^attempts minutes
            $delay = pow(2, $job->attempts) * 60;
            $job->availableAt = date('Y-m-d H:i:s', time() + $delay);
        }

        $job->save();
    }

    /**
     * Release a job back to the queue for retry.
     */
    public function releaseJob(QueueJob $job, int $delay = 0): void
    {
        $job->status = QueueJob::STATUS_PENDING;
        $job->reservedAt = null;
        $job->availableAt = date('Y-m-d H:i:s', time() + $delay);
        $job->save();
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
