<?php

declare(strict_types=1);

namespace Tests\CrisperCode\Service;

use CrisperCode\Database\SchemaManager;
use CrisperCode\Entity\QueueJob;
use CrisperCode\EntityFactory;
use CrisperCode\EntityManager\QueueJobManager;
use CrisperCode\Queue\Backend\DatabaseQueueBackend;
use CrisperCode\Queue\QueueStats;
use CrisperCode\Service\QueueService;
use MeekroDB;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Uses the database backend, so arguments passed to push() in the wrong order show in the stored job.
 */
class QueueServiceTest extends TestCase
{
    private MeekroDB $db;
    private DatabaseQueueBackend $backend;
    private QueueService $service;

    protected function setUp(): void
    {
        if (!isSQLiteAvailable()) {
            $this->markTestSkipped('SQLite PDO extension not available');
        }

        $this->db = createTestDatabase();

        $schemaManager = new SchemaManager($this->db);
        $schemaManager->setQuiet(true);
        $schemaManager->syncTable(QueueJob::class);

        $manager = new QueueJobManager($this->db, new EntityFactory($this->db), new NullLogger());
        $this->backend = new DatabaseQueueBackend($manager, $this->db);
        $this->service = new QueueService($this->backend, new NullLogger());
    }

    public function testADispatchedJobCanBeClaimedFromTheDefaultQueueAtOnce(): void
    {
        $payload = ['note' => 7, 'tags' => ['a', 'b'], 'title' => 'Grüße'];

        $id = $this->service->dispatch('App\\SendMail', $payload);

        $this->assertSame(1, $this->service->getStats()->pending);
        $this->assertSame(0, (int) $this->row($id)['priority']);
        $job = $this->backend->claim('default');
        $this->assertNotNull($job);
        $this->assertSame($id, $job->id);
        $this->assertSame('default', $job->queue);
        $this->assertSame('App\\SendMail', $job->handler);
        $this->assertSame($payload, $job->payload);
        $this->assertSame(1, $job->attempts);
        $this->assertSame(3, $job->maxAttempts);
    }

    public function testDispatchStoresTheQueueDelayAndPriority(): void
    {
        $id = $this->service->dispatch('App\\SendMail', [], 'mail', 300, 5);

        $row = $this->row($id);
        $this->assertSame('mail', $row['queue']);
        $this->assertSame(5, (int) $row['priority']);
        $this->assertEqualsWithDelta(time() + 300, strtotime($row['available_at']), 2);
        $this->assertNull($this->backend->claim('mail'));
    }

    public function testStatsAreThoseOfTheGivenQueue(): void
    {
        $this->service->dispatch('App\\SendMail', [], 'mail');
        $this->service->dispatch('App\\SendMail', [], 'mail');
        $this->service->dispatch('App\\SendMail', [], 'mail');
        $this->service->dispatch('App\\Reindex', []);
        $this->assertNotNull($this->backend->claim('mail'));

        $this->assertEquals(
            new QueueStats(pending: 2, processing: 1, completed: 0, failed: 0),
            $this->service->getStats('mail')
        );
    }

    public function testPruneKeepsADayOfFinishedJobsUnlessToldOtherwise(): void
    {
        $this->completeJob(86400 + 60);
        $yesterday = $this->completeJob(86400 - 60);
        $recent = $this->completeJob(60);

        $this->assertSame(1, $this->service->prune());
        $this->assertSame([$yesterday, $recent], $this->jobIds());

        $this->assertSame(1, $this->service->prune(3600));
        $this->assertSame([$recent], $this->jobIds());
    }

    private function completeJob(int $secondsAgo): string
    {
        $id = $this->service->dispatch('App\\SendMail', []);
        $this->db->update('queue_jobs', [
            'status' => QueueJob::STATUS_COMPLETED,
            'completed_at' => date('Y-m-d H:i:s', time() - $secondsAgo),
        ], 'id = %i', (int) $id);

        return $id;
    }

    /**
     * @return list<string>
     */
    private function jobIds(): array
    {
        return array_map(strval(...), $this->db->queryFirstColumn('SELECT id FROM queue_jobs ORDER BY id'));
    }

    /**
     * @return array<string, mixed>
     */
    private function row(string $id): array
    {
        $row = $this->db->queryFirstRow('SELECT * FROM queue_jobs WHERE id = %i', (int) $id);
        $this->assertNotNull($row);

        return $row;
    }
}
