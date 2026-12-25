<?php

declare(strict_types=1);

namespace Tests\CrisperCode\EntityManager;

use CrisperCode\Database\SchemaManager;
use CrisperCode\Entity\QueueJob;
use CrisperCode\EntityFactory;
use CrisperCode\EntityManager\QueueJobManager;
use CrisperCode\Queue\Backend\DatabaseQueueBackend;
use MeekroDB;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Claim semantics, against a real SQLite database rather than a mocked
 * connection: what is being tested is which row a second caller can still
 * reach after the first has claimed one, and a mock cannot answer that.
 */
class QueueJobManagerTest extends TestCase
{
    private MeekroDB $db;
    private QueueJobManager $manager;
    private bool $inRival = false;
    private TestHandler $log;
    private LoggerInterface $logger;

    protected function setUp(): void
    {
        if (!isSQLiteAvailable()) {
            $this->markTestSkipped('SQLite PDO extension not available');
        }

        $this->db = createTestDatabase();

        $schemaManager = new SchemaManager($this->db);
        $schemaManager->setQuiet(true);
        $schemaManager->syncTable(QueueJob::class);

        $this->log = new TestHandler();
        $this->logger = new Logger('test', [$this->log]);
        $this->manager = new QueueJobManager($this->db, new EntityFactory($this->db), $this->logger);
    }

    public function testClaimReturnsNullOnAnEmptyQueue(): void
    {
        $this->assertNull($this->manager->claimNextJob('default'));
    }

    public function testClaimReservesTheJobAndCountsTheAttempt(): void
    {
        $id = $this->pushJob('default');

        $job = $this->manager->claimNextJob('default');

        $this->assertInstanceOf(QueueJob::class, $job);
        $this->assertSame($id, $job->id);
        $this->assertSame(QueueJob::STATUS_PROCESSING, $job->status);
        $this->assertSame(1, $job->attempts);
        $this->assertNotNull($job->reservedAt);

        // The entity the caller is handed and the row on disk agree.
        $row = $this->row($id);
        $this->assertSame(QueueJob::STATUS_PROCESSING, $row['status']);
        $this->assertSame(1, (int) $row['attempts']);
        $this->assertSame($job->reservedAt, $row['reserved_at']);
    }

    public function testClaimTakesHighestPriorityThenOldestFirst(): void
    {
        $low = $this->pushJob('default');
        $high = $this->pushJob('default', ['priority' => 5]);
        $secondLow = $this->pushJob('default');

        $claimed = [];
        for ($i = 0; $i < 3; $i++) {
            $job = $this->manager->claimNextJob('default');
            $this->assertNotNull($job);
            $claimed[] = $job->id;
        }

        $this->assertSame([$high, $low, $secondLow], $claimed);
        $this->assertNull($this->manager->claimNextJob('default'));
    }

    public function testClaimIgnoresOtherQueuesAndJobsNotYetAvailable(): void
    {
        $this->pushJob('other');
        $this->pushJob('default', ['available_at' => date('Y-m-d H:i:s', time() + 3600)]);

        $this->assertNull($this->manager->claimNextJob('default'));
    }

    public function testClaimDoesNotHandOutTheSameJobTwice(): void
    {
        $id = $this->pushJob('default');

        $first = $this->manager->claimNextJob('default');
        $this->assertNotNull($first);
        $this->assertSame($id, $first->id);
        $this->assertNull($this->manager->claimNextJob('default'));
    }

    /**
     * The race the conditional UPDATE exists for.
     *
     * Two workers SELECT the same pending row before either has written. The
     * pre_run hook is the interleaving: it fires when the first claimer's
     * UPDATE is about to run, and lets a second manager complete its whole
     * claim first. Exactly one of them must come away with the job, and the
     * row must record one attempt, not two.
     */
    public function testConcurrentClaimersCannotBothTakeTheSameJob(): void
    {
        $id = $this->pushJob('default');

        $rival = new QueueJobManager($this->db, new EntityFactory($this->db), $this->logger);
        $rivalJob = null;
        $interleaved = false;

        $this->db->addHook('pre_run', function (array $args) use (
            $rival,
            &$rivalJob,
            &$interleaved
        ): void {
            if ($interleaved || !str_starts_with(ltrim($args['query']), 'UPDATE queue_jobs')) {
                return;
            }

            // Re-entrant, so it must not arm itself again for the rival's own
            // UPDATE.
            $interleaved = true;
            $rivalJob = $rival->claimNextJob('default');
        });

        $job = $this->manager->claimNextJob('default');

        $this->assertTrue($interleaved, 'the interleaving hook never fired');
        $this->assertNotNull($rivalJob, 'the worker that got there first came away empty-handed');
        $this->assertSame($id, $rivalJob->id);
        // The loser is told the queue is empty rather than handed a job that
        // is already someone else's.
        $this->assertNull($job);

        $row = $this->row($id);
        $this->assertSame(QueueJob::STATUS_PROCESSING, $row['status']);
        $this->assertSame(1, (int) $row['attempts'], 'the job was reserved twice');
    }

    /**
     * Same race, on the reclaim path: a timed-out reservation is taken over by
     * one caller only.
     */
    public function testConcurrentReclaimersCannotBothTakeTheSameStaleJob(): void
    {
        $id = $this->pushJob('default', [
            'status' => QueueJob::STATUS_PROCESSING,
            'reserved_at' => date('Y-m-d H:i:s', time() - 600),
            'attempts' => 1,
        ]);

        $rival = new QueueJobManager($this->db, new EntityFactory($this->db), $this->logger);
        $rivalJob = null;
        $interleaved = false;

        $this->db->addHook('pre_run', function (array $args) use (
            $rival,
            &$rivalJob,
            &$interleaved
        ): void {
            if ($interleaved || !str_starts_with(ltrim($args['query']), 'UPDATE queue_jobs')) {
                return;
            }

            $interleaved = true;
            $rivalJob = $rival->claimNextJob('default', 60);
        });

        $job = $this->manager->claimNextJob('default', 60);

        $this->assertTrue($interleaved, 'the interleaving hook never fired');
        $this->assertNotNull($rivalJob);
        $this->assertSame($id, $rivalJob->id);
        $this->assertNull($job);
        $this->assertSame(2, (int) $this->row($id)['attempts'], 'the job was reclaimed twice');
    }

    /**
     * Losing a reclaim race must not be read as an empty queue: the worker
     * would back off with reclaimable work still sitting there.
     */
    public function testAReclaimerThatLosesARaceTakesTheNextStaleJob(): void
    {
        $stale = date('Y-m-d H:i:s', time() - 600);
        $first = $this->pushJob('default', [
            'status' => QueueJob::STATUS_PROCESSING,
            'reserved_at' => $stale,
            'attempts' => 1,
        ]);
        $second = $this->pushJob('default', [
            'status' => QueueJob::STATUS_PROCESSING,
            'reserved_at' => $stale,
            'attempts' => 1,
        ]);

        $rival = new QueueJobManager($this->db, new EntityFactory($this->db), $this->logger);
        $rivalJob = null;
        $interleaved = false;

        $this->db->addHook('pre_run', function (array $args) use (
            $rival,
            &$rivalJob,
            &$interleaved
        ): void {
            if ($interleaved || !str_starts_with(ltrim($args['query']), 'UPDATE queue_jobs')) {
                return;
            }

            $interleaved = true;
            $rivalJob = $rival->claimNextJob('default', 60);
        });

        $job = $this->manager->claimNextJob('default', 60);

        $this->assertTrue($interleaved, 'the interleaving hook never fired');
        $this->assertNotNull($rivalJob);
        $this->assertSame($first, $rivalJob->id);
        $this->assertNotNull($job, 'the loser reported an empty queue');
        $this->assertSame($second, $job->id);
    }

    public function testClaimReclaimsAReservationPastItsTimeout(): void
    {
        $id = $this->pushJob('default', [
            'status' => QueueJob::STATUS_PROCESSING,
            'reserved_at' => date('Y-m-d H:i:s', time() - 120),
            'attempts' => 1,
        ]);

        $job = $this->manager->claimNextJob('default', 60);

        $this->assertNotNull($job);
        $this->assertSame($id, $job->id);
        $this->assertSame(QueueJob::STATUS_PROCESSING, $job->status);
        $this->assertSame(2, $job->attempts);
        $this->assertSame(2, (int) $this->row($id)['attempts']);
    }

    public function testClaimLeavesAReservationInsideItsTimeoutAlone(): void
    {
        $this->pushJob('default', [
            'status' => QueueJob::STATUS_PROCESSING,
            'reserved_at' => date('Y-m-d H:i:s', time() - 5),
            'attempts' => 1,
        ]);

        $this->assertNull($this->manager->claimNextJob('default', 60));
    }

    public function testPendingWorkIsPreferredToReclaimableWork(): void
    {
        $this->pushJob('default', [
            'status' => QueueJob::STATUS_PROCESSING,
            'reserved_at' => date('Y-m-d H:i:s', time() - 600),
            'attempts' => 1,
        ]);
        $pending = $this->pushJob('default');

        $job = $this->manager->claimNextJob('default', 60);
        $this->assertNotNull($job);
        $this->assertSame($pending, $job->id);
    }

    public function testATimedOutJobOfHigherPriorityGoesBeforePendingWork(): void
    {
        $pending = $this->pushJob('default', ['priority' => -10]);
        $urgent = $this->pushTimedOutJob();

        $this->assertSame([$urgent, $pending], $this->claimAll());
    }

    public function testATimedOutJobOfLowerPriorityWaitsForPendingWork(): void
    {
        $bulk = $this->pushTimedOutJob(['priority' => -10]);
        $pending = $this->pushJob('default');

        $this->assertSame([$pending, $bulk], $this->claimAll());
    }

    public function testTimedOutJobsGoByPriorityThenOldestReservation(): void
    {
        $lowOldest = $this->pushTimedOutJob([
            'priority' => -10,
            'reserved_at' => date('Y-m-d H:i:s', time() - 900),
        ]);
        $highNewer = $this->pushTimedOutJob(['reserved_at' => date('Y-m-d H:i:s', time() - 300)]);
        $highOlder = $this->pushTimedOutJob();

        $this->assertSame([$highOlder, $highNewer, $lowOldest], $this->claimAll());
    }

    public function testAHigherPriorityJobInsideItsTimeoutIsLeftAlone(): void
    {
        $running = $this->pushTimedOutJob([
            'priority' => 5,
            'reserved_at' => date('Y-m-d H:i:s', time() - 5),
        ]);
        $pending = $this->pushJob('default');

        $this->assertSame([$pending], $this->claimAll());
        $this->assertSame(1, (int) $this->row($running)['attempts']);
    }

    public function testAJobThatTimesOutOnItsLastAttemptFails(): void
    {
        $id = $this->pushTimedOutJob(['attempts' => 3]);

        $this->assertNull($this->manager->claimNextJob('default', 60));

        $row = $this->row($id);
        $this->assertSame(QueueJob::STATUS_FAILED, $row['status']);
        $this->assertSame(3, (int) $row['attempts']);
        $this->assertNotNull($row['failed_at']);
        $this->assertSame('Worker stopped responding on the final attempt', $row['error']);

        $records = $this->log->getRecords();
        $this->assertCount(1, $records);
        $this->assertSame(Level::Error, $records[0]->level);
        $this->assertSame('Job failed', $records[0]->message);
        $this->assertSame([
            'job_id' => (string) $id,
            'handler' => 'Tests\\CrisperCode\\NullHandler',
            'error' => 'Worker stopped responding on the final attempt',
            'attempts' => 3,
        ], $records[0]->context);
    }

    /**
     * More exhausted jobs than there are retries for a lost claim race.
     *
     * @param array<string, mixed> $next
     */
    #[DataProvider('nextJobProvider')]
    public function testExhaustedJobsDoNotHideTheNextJob(array $next): void
    {
        for ($i = 0; $i < 20; $i++) {
            $this->pushTimedOutJob(['attempts' => 3, 'priority' => 5]);
        }
        $id = $this->pushJob('default', $next);

        $job = $this->manager->claimNextJob('default', 60);

        $this->assertNotNull($job);
        $this->assertSame($id, $job->id);
        $this->assertSame(20, $this->manager->getStats('default')['failed']);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function nextJobProvider(): array
    {
        return [
            'pending' => [[]],
            'timed out' => [[
                'status' => QueueJob::STATUS_PROCESSING,
                'reserved_at' => date('Y-m-d H:i:s', time() - 600),
                'attempts' => 1,
            ]],
        ];
    }

    public function testExhaustedJobsFailedByAnotherWorkerDoNotHideTheNextJob(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $this->pushTimedOutJob(['attempts' => 3, 'priority' => 5]);
        }
        $id = $this->pushJob('default');

        $rivalFailures = 0;
        $this->beforeEachUpdate(function () use (&$rivalFailures): void {
            $exhausted = $this->db->queryFirstField(
                'SELECT id FROM queue_jobs WHERE status = %s AND attempts = 3 ORDER BY id LIMIT 1',
                QueueJob::STATUS_PROCESSING
            );
            if ($exhausted !== null) {
                $rivalFailures++;
                $this->db->update('queue_jobs', ['status' => QueueJob::STATUS_FAILED], 'id = %i', $exhausted);
            }
        });

        $job = $this->manager->claimNextJob('default', 60);

        $this->assertSame(20, $rivalFailures);
        $this->assertNotNull($job);
        $this->assertSame($id, $job->id);
    }

    /**
     * A caller's own transaction can keep showing exhausted jobs that the
     * UPDATE no longer matches. The trigger has the same effect.
     *
     * @param array<string, mixed> $next
     */
    #[DataProvider('nextJobProvider')]
    public function testExhaustedJobsThatCannotBeFailedDoNotHideTheNextJob(array $next): void
    {
        for ($i = 0; $i < 20; $i++) {
            $this->pushTimedOutJob(['attempts' => 3, 'priority' => 5]);
        }
        $id = $this->pushJob('default', $next);
        $this->db->query(
            "CREATE TRIGGER keep_processing BEFORE UPDATE ON queue_jobs WHEN NEW.status = 'failed'
            BEGIN SELECT RAISE(IGNORE); END"
        );

        $job = $this->manager->claimNextJob('default', 60);

        $this->assertNotNull($job);
        $this->assertSame($id, $job->id);
        $this->assertSame([], $this->log->getRecords());
    }

    public function testASlowWorkerCompletesAJobAlreadyMarkedFailed(): void
    {
        $id = $this->pushTimedOutJob(['attempts' => 3]);
        $this->assertNull($this->manager->claimNextJob('default', 60));
        $this->assertNotNull($this->row($id)['failed_at']);

        (new DatabaseQueueBackend($this->manager, $this->db))->complete((string) $id);

        $row = $this->row($id);
        $this->assertSame(QueueJob::STATUS_COMPLETED, $row['status']);
        $this->assertNotNull($row['completed_at']);
        $this->assertNull($row['failed_at']);
        $this->assertNull($row['error']);
    }

    /**
     * @param array<string, mixed> $change
     */
    #[DataProvider('concurrentChangeProvider')]
    public function testAJobThatChangesBeforeItIsFailedIsLeftAlone(array $change): void
    {
        $id = $this->pushTimedOutJob(['attempts' => 3]);

        $changed = false;
        $this->beforeEachUpdate(function () use ($id, $change, &$changed): void {
            $changed = true;
            $this->db->update('queue_jobs', $change, 'id = %i', $id);
        });

        $this->assertNull($this->manager->claimNextJob('default', 60));

        $this->assertTrue($changed, 'nothing tried to fail the job');
        $row = $this->row($id);
        $this->assertSame($change['status'], $row['status']);
        $this->assertNull($row['failed_at']);
        $this->assertNull($row['error']);
        $this->assertSame(3, (int) $row['attempts']);
        $this->assertSame([], $this->log->getRecords());
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function concurrentChangeProvider(): array
    {
        return [
            'completed' => [['status' => QueueJob::STATUS_COMPLETED]],
            'reserved again' => [[
                'status' => QueueJob::STATUS_PROCESSING,
                'reserved_at' => date('Y-m-d H:i:s', time() + 60),
            ]],
        ];
    }

    public function testLosingAHigherPriorityReclaimStillYieldsAJob(): void
    {
        $urgent = $this->pushTimedOutJob();
        $pending = $this->pushJob('default', ['priority' => -10]);

        $rival = new QueueJobManager($this->db, new EntityFactory($this->db), $this->logger);
        $rivalJob = null;
        $interleaved = false;
        $this->beforeEachUpdate(function () use ($rival, &$rivalJob, &$interleaved): void {
            if (!$interleaved) {
                $interleaved = true;
                $rivalJob = $rival->claimNextJob('default', 60);
            }
        });

        $job = $this->manager->claimNextJob('default', 60);

        $this->assertNotNull($rivalJob);
        $this->assertSame($urgent, $rivalJob->id);
        $this->assertNotNull($job);
        $this->assertSame($pending, $job->id);
    }

    /**
     * Asserted against a mock: "no transaction was opened" is a statement
     * about the calls, not about the rows a real connection would leave.
     */
    public function testEmptyPollOpensNoTransaction(): void
    {
        /** @var MeekroDB&MockObject $db */
        $db = $this->createMock(MeekroDB::class);
        $db->expects($this->never())->method('startTransaction');
        $db->expects($this->never())->method('commit');
        $db->expects($this->never())->method('rollback');
        $db->method('queryFirstRow')->willReturn(null);
        // SELECTs go through queryFirstRow(), writes through query().
        $db->expects($this->never())->method('query');

        $manager = new QueueJobManager($db, new EntityFactory($this->db), $this->logger);

        $this->assertNull($manager->claimNextJob('default'));
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function pushTimedOutJob(array $overrides = []): int
    {
        return $this->pushJob('default', array_merge([
            'status' => QueueJob::STATUS_PROCESSING,
            'reserved_at' => date('Y-m-d H:i:s', time() - 600),
            'attempts' => 1,
        ], $overrides));
    }

    /**
     * @return list<int> Job ids in the order they were claimed.
     */
    private function claimAll(): array
    {
        $ids = [];
        while (($job = $this->manager->claimNextJob('default', 60)) !== null) {
            $ids[] = $job->id;
        }

        return $ids;
    }

    /**
     * Run a rival's work just before each UPDATE the manager under test makes.
     */
    private function beforeEachUpdate(callable $rivalWork): void
    {
        $this->db->addHook('pre_run', function (array $args) use ($rivalWork): void {
            if ($this->inRival || !str_starts_with(ltrim($args['query']), 'UPDATE queue_jobs')) {
                return;
            }

            $this->inRival = true;
            $rivalWork();
            $this->inRival = false;
        });
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function pushJob(string $queue, array $overrides = []): int
    {
        $this->db->insert('queue_jobs', array_merge([
            'queue' => $queue,
            'handler' => 'Tests\\CrisperCode\\NullHandler',
            'payload' => '{}',
            'status' => QueueJob::STATUS_PENDING,
            'attempts' => 0,
            'max_attempts' => 3,
            'priority' => 0,
            'available_at' => date('Y-m-d H:i:s', time() - 1),
            'created_at' => date('Y-m-d H:i:s'),
        ], $overrides));

        return (int) $this->db->insertId();
    }

    /**
     * @return array<string, mixed>
     */
    private function row(int $id): array
    {
        $row = $this->db->queryFirstRow('SELECT * FROM queue_jobs WHERE id = %i', $id);
        $this->assertNotNull($row);

        return $row;
    }
}
