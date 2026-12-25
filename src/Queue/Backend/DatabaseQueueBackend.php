<?php

declare(strict_types=1);

namespace CrisperCode\Queue\Backend;

use CrisperCode\Entity\QueueJob;
use CrisperCode\EntityManager\QueueJobManager;
use CrisperCode\Queue\QueueBackendInterface;
use CrisperCode\Queue\QueueJobData;
use CrisperCode\Queue\QueueStats;
use MeekroDB;

/**
 * Database-backed queue implementation.
 *
 * @package CrisperCode\Queue\Backend
 */
class DatabaseQueueBackend implements QueueBackendInterface
{
    public function __construct(
        private QueueJobManager $queueJobManager,
        private MeekroDB $db
    ) {
    }

    public function push(
        string $queue,
        string $handler,
        array $payload,
        int $delay = 0,
        int $priority = 0
    ): string {
        $job = new QueueJob($this->db);
        $job->queue = $queue;
        $job->handler = $handler;

        $json = json_encode($payload);
        if ($json === false) {
            $json = '{}';
        }
        $job->payload = $json;

        $job->priority = $priority;
        $job->availableAt = date('Y-m-d H:i:s', time() + $delay);
        $job->save();

        return (string) $job->id;
    }

    public function claim(string $queue, int $timeout = 60): ?QueueJobData
    {
        $job = $this->queueJobManager->claimNextJob($queue, $timeout);

        if ($job === null) {
            return null;
        }

        return $this->toJobData($job);
    }

    public function complete(QueueJobData $job): bool
    {
        return $this->queueJobManager->markCompleted($this->toJob($job));
    }

    public function fail(QueueJobData $job, string $error): bool
    {
        return $this->queueJobManager->markFailed($this->toJob($job), $error);
    }

    public function release(QueueJobData $job, int $delay = 0): bool
    {
        return $this->queueJobManager->releaseJob($this->toJob($job), $delay);
    }

    public function getStats(string $queue): QueueStats
    {
        $stats = $this->queueJobManager->getStats($queue);

        return new QueueStats(
            pending: $stats['pending'],
            processing: $stats['processing'],
            completed: $stats['completed'],
            failed: $stats['failed']
        );
    }

    public function prune(int $olderThanSeconds): int
    {
        return $this->queueJobManager->pruneOldJobs($olderThanSeconds);
    }

    /**
     * Holds only what claim() returned. Never save() it.
     */
    private function toJob(QueueJobData $data): QueueJob
    {
        $job = new QueueJob($this->db);
        $job->id = (int) $data->id;
        $job->queue = $data->queue;
        $job->handler = $data->handler;
        $job->payload = json_encode($data->payload) ?: '{}';
        $job->attempts = $data->attempts;
        $job->maxAttempts = $data->maxAttempts;

        return $job;
    }

    /**
     * Convert QueueJob entity to QueueJobData value object.
     */
    private function toJobData(QueueJob $job): QueueJobData
    {
        $payload = json_decode($job->payload, true);
        if (!is_array($payload)) {
            $payload = [
                '_raw_payload' => $job->payload,
                '_json_error' => json_last_error_msg(),
            ];
        }

        return new QueueJobData(
            id: (string) $job->id,
            queue: $job->queue,
            handler: $job->handler,
            payload: $payload,
            attempts: $job->attempts,
            maxAttempts: $job->maxAttempts
        );
    }
}
