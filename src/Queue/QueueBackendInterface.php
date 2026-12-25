<?php

declare(strict_types=1);

namespace CrisperCode\Queue;

/**
 * Interface for queue backend implementations.
 *
 * Allows swapping between database, Redis, SQS, or other queue backends.
 *
 * @package CrisperCode\Queue
 */
interface QueueBackendInterface
{
    /**
     * Push a new job to the queue.
     *
     * @param string $queue Queue name
     * @param string $handler Fully qualified class name of job handler
     * @param array<string, mixed> $payload Job data
     * @param int $delay Delay in seconds before job becomes available
     * @param int $priority Job priority (higher = more important)
     * @return string Job ID
     */
    public function push(
        string $queue,
        string $handler,
        array $payload,
        int $delay = 0,
        int $priority = 0
    ): string;

    /**
     * Claim the next available job from the queue (atomic operation).
     *
     * @param string $queue Queue name
     * @param int $timeout Reservation timeout in seconds
     * @return QueueJobData|null Job data if available, null if queue is empty
     */
    public function claim(string $queue, int $timeout = 60): ?QueueJobData;

    /**
     * Mark a job as successfully completed.
     *
     * Also accepts a job that was marked failed when this attempt, its last, timed out.
     *
     * @param QueueJobData $job As returned by claim()
     * @return bool False, with nothing changed, if this worker no longer holds the job
     */
    public function complete(QueueJobData $job): bool;

    /**
     * Mark a job as failed.
     *
     * If the job has not exceeded its max attempts, it will be retried.
     * Otherwise, it will be marked as permanently failed.
     *
     * @param QueueJobData $job As returned by claim()
     * @return bool False, with nothing changed, if this worker no longer holds the job
     */
    public function fail(QueueJobData $job, string $error): bool;

    /**
     * Release a job back to the queue for retry.
     *
     * @param QueueJobData $job As returned by claim()
     * @param int $delay Delay in seconds before retry
     * @return bool False, with nothing changed, if this worker no longer holds the job
     */
    public function release(QueueJobData $job, int $delay = 0): bool;

    /**
     * Get statistics for a specific queue.
     *
     * @param string $queue Queue name
     * @return QueueStats Queue statistics
     */
    public function getStats(string $queue): QueueStats;

    /**
     * Prune old completed and failed jobs.
     *
     * @param int $olderThanSeconds Only prune jobs older than this
     * @return int Number of jobs pruned
     */
    public function prune(int $olderThanSeconds): int;
}
