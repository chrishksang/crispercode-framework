<?php

declare(strict_types=1);

namespace Tests\CrisperCode\EntityManager;

use CrisperCode\Attribute\EntityManagerAttribute;
use CrisperCode\Database\SchemaManager;
use CrisperCode\Entity\QueueJob;
use CrisperCode\EntityFactory;
use CrisperCode\EntityManager\QueueJobManager;
use CrisperCode\Queue\Backend\DatabaseQueueBackend;
use CrisperCode\Queue\QueueStats;
use MeekroDB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Tests\CrisperCode\Fixtures\RecordingLogger;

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
    private RecordingLogger $logger;

    protected function setUp(): void
    {
        if (!isSQLiteAvailable()) {
            $this->markTestSkipped('SQLite PDO extension not available');
        }

        $this->db = createTestDatabase();

        $schemaManager = new SchemaManager($this->db);
        $schemaManager->setQuiet(true);
        $schemaManager->syncTable(QueueJob::class);

        $this->logger = new RecordingLogger();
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

        $this->assertSame([[
            'level' => 'error',
            'message' => 'Job failed',
            'context' => [
                'job_id' => (string) $id,
                'handler' => 'Tests\\CrisperCode\\NullHandler',
                'error' => 'Worker stopped responding on the final attempt',
                'attempts' => 3,
            ],
        ]], $this->logger->records);
    }

    /**
     * @param array<string, mixed> $next
     */
    #[DataProvider('nextJobProvider')]
    public function testExhaustedJobsDoNotHideTheNextJob(array $next): void
    {
        $this->pushExhaustedJobs();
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
        $this->pushExhaustedJobs();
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
     * The trigger stands in for a caller's transaction that still shows
     * exhausted jobs the UPDATE no longer matches.
     *
     * @param array<string, mixed> $next
     */
    #[DataProvider('nextJobProvider')]
    public function testExhaustedJobsThatCannotBeFailedDoNotHideTheNextJob(array $next): void
    {
        $this->pushExhaustedJobs();
        $id = $this->pushJob('default', $next);
        $this->db->query(
            "CREATE TRIGGER keep_processing BEFORE UPDATE ON queue_jobs WHEN NEW.status = 'failed'
            BEGIN SELECT RAISE(IGNORE); END"
        );

        $job = $this->manager->claimNextJob('default', 60);

        $this->assertNotNull($job);
        $this->assertSame($id, $job->id);
        $this->assertSame([], $this->logger->records);
    }

    public function testAJobMarkedFailedCanOnlyBeCompleted(): void
    {
        $id = $this->pushJob('default', ['attempts' => 2]);
        $backend = new DatabaseQueueBackend($this->manager, $this->db);
        $slow = $backend->claim('default');
        $this->assertNotNull($slow);
        $this->expireReservation($id);
        $this->assertNull($backend->claim('default'));
        $failed = $this->row($id);
        $this->assertNotNull($failed['failed_at']);

        $this->assertFalse($backend->fail($slow, 'broken'));
        $this->assertFalse($backend->release($slow));
        $this->assertSame($failed, $this->row($id));

        $this->assertTrue($backend->complete($slow));
        $this->assertFalse($backend->complete($slow));

        $row = $this->row($id);
        $this->assertSame(QueueJob::STATUS_COMPLETED, $row['status']);
        $this->assertNotNull($row['completed_at']);
        $this->assertNull($row['failed_at']);
        $this->assertNull($row['error']);
    }

    /**
     * A claim that went through on a stale read would hold the job under the
     * wrong attempt number, and could never finish it.
     *
     * @param array<string, mixed> $row
     */
    #[DataProvider('claimableProvider')]
    public function testAClaimedJobIsHeldEvenIfARivalHadItSinceTheSelect(array $row, int $attempts): void
    {
        $id = $this->pushJob('default', $row);
        $interleaved = false;
        $this->beforeEachUpdate(function () use ($id, $row, &$interleaved): void {
            if (!$interleaved) {
                $interleaved = true;
                // Claimed and given back, or taken over and timed out again.
                $this->db->update('queue_jobs', ['attempts' => ($row['attempts'] ?? 0) + 1], 'id = %i', $id);
            }
        });

        $job = $this->manager->claimNextJob('default', 60);

        $this->assertNotNull($job);
        $this->assertSame($attempts, $job->attempts);
        $this->assertSame($attempts, (int) $this->row($id)['attempts']);
        $this->assertTrue($this->manager->markCompleted($job));
    }

    /**
     * @return array<string, array{array<string, mixed>, int}>
     */
    public static function claimableProvider(): array
    {
        return [
            'pending' => [[], 2],
            'timed out' => [[
                'status' => QueueJob::STATUS_PROCESSING,
                'reserved_at' => date('Y-m-d H:i:s', time() - 600),
                'attempts' => 1,
                'max_attempts' => 5,
            ], 3],
        ];
    }

    public function testAnOverriddenManagerMethodSeesWhichJobItIs(): void
    {
        $this->pushJob('default', ['payload' => '{"note":7}']);
        $manager = new #[EntityManagerAttribute(entityClass: QueueJob::class)] class (
            $this->db,
            new EntityFactory($this->db),
            $this->logger
        ) extends QueueJobManager {
            /** @var list<string> */
            public array $seen = [];

            public function markFailed(QueueJob $job, string $error): bool
            {
                $this->seen = [$job->queue, $job->handler, $job->payload];

                return parent::markFailed($job, $error);
            }
        };
        $backend = new DatabaseQueueBackend($manager, $this->db);
        $job = $backend->claim('default');
        $this->assertNotNull($job);

        $this->assertTrue($backend->fail($job, 'broken'));
        $this->assertSame(['default', 'Tests\\CrisperCode\\NullHandler', '{"note":7}'], $manager->seen);
    }

    /**
     * @param callable(QueueJobManager, QueueJob): bool $finish
     */
    #[DataProvider('finishProvider')]
    public function testAWorkerCannotFinishAJobAnotherHasReclaimed(callable $finish): void
    {
        $id = $this->pushJob('default');
        $late = $this->manager->claimNextJob('default');
        $this->assertNotNull($late);
        $this->expireReservation($id);
        $this->assertNotNull($this->manager->claimNextJob('default'));
        $reclaimed = $this->row($id);

        $held = $finish($this->manager, $late);

        $this->assertSame($reclaimed, $this->row($id));
        $this->assertFalse($held);
        $this->assertSame(QueueJob::STATUS_PROCESSING, $late->status);
    }

    /**
     * @param callable(QueueJobManager, QueueJob): bool $finish
     */
    #[DataProvider('finishProvider')]
    public function testAReclaimJustBeforeTheUpdateWins(callable $finish): void
    {
        $id = $this->pushJob('default');
        $late = $this->manager->claimNextJob('default');
        $this->assertNotNull($late);

        $this->beforeEachUpdate(function () use ($id): void {
            $this->db->update('queue_jobs', ['attempts' => 2], ['id' => $id]);
        });

        $held = $finish($this->manager, $late);

        $row = $this->row($id);
        $this->assertSame(QueueJob::STATUS_PROCESSING, $row['status']);
        $this->assertSame(2, (int) $row['attempts']);
        $this->assertFalse($held);
    }

    /**
     * @param callable(QueueJobManager, QueueJob): bool $finish
     */
    #[DataProvider('finishProvider')]
    public function testAHeldJobIsFinishedOnce(callable $finish): void
    {
        $id = $this->pushJob('default');
        $job = $this->manager->claimNextJob('default');
        $this->assertNotNull($job);
        $again = clone $job;

        $this->assertTrue($finish($this->manager, $job));

        $finished = $this->row($id);
        $this->assertNotSame(QueueJob::STATUS_PROCESSING, $finished['status']);
        $this->assertSame($finished['status'], $job->status);

        $this->assertFalse($finish($this->manager, $again));
        $this->assertSame($finished, $this->row($id));
    }

    /**
     * @param callable(QueueJobManager, QueueJob): bool $finish
     */
    #[DataProvider('finishProvider')]
    public function testFinishingAPrunedJobChangesNothing(callable $finish): void
    {
        $id = $this->pushJob('default');
        $job = $this->manager->claimNextJob('default');
        $this->assertNotNull($job);
        $this->db->delete('queue_jobs', 'id = %i', $id);

        $this->assertFalse($finish($this->manager, $job));
        $this->assertSame(0, (int) $this->db->queryFirstField('SELECT COUNT(*) FROM queue_jobs'));
    }

    /**
     * @return array<string, array{callable(QueueJobManager, QueueJob): bool}>
     */
    public static function finishProvider(): array
    {
        return [
            'complete' => [static fn (QueueJobManager $m, QueueJob $job) => $m->markCompleted($job)],
            'fail' => [static fn (QueueJobManager $m, QueueJob $job) => $m->markFailed($job, 'broken')],
            'release' => [static fn (QueueJobManager $m, QueueJob $job) => $m->releaseJob($job)],
        ];
    }

    #[DataProvider('attemptLimitProvider')]
    public function testFailingAJobUsesItsOwnAttemptLimit(int $attempts, int $maxAttempts, string $status): void
    {
        $id = $this->pushJob('default', ['attempts' => $attempts - 1, 'max_attempts' => $maxAttempts]);
        $backend = new DatabaseQueueBackend($this->manager, $this->db);
        $job = $backend->claim('default');
        $this->assertNotNull($job);

        $earliest = time() + 2 ** $attempts * 60;
        $this->assertTrue($backend->fail($job, 'broken'));

        $row = $this->row($id);
        $this->assertSame($status, $row['status']);
        $this->assertSame('broken', $row['error']);
        $this->assertSame($maxAttempts, (int) $row['max_attempts']);
        if ($status === QueueJob::STATUS_PENDING) {
            $this->assertNull($row['reserved_at']);
            $this->assertNull($row['failed_at']);
            $this->assertEqualsWithDelta($earliest, strtotime($row['available_at']), 2);
        } else {
            $this->assertNotNull($row['failed_at']);
        }
    }

    /**
     * @return array<string, array{int, int, string}>
     */
    public static function attemptLimitProvider(): array
    {
        return [
            'limit above the default' => [3, 5, QueueJob::STATUS_PENDING],
            'limit below the default' => [1, 1, QueueJob::STATUS_FAILED],
        ];
    }

    public function testAReleasedJobWaitsForItsDelay(): void
    {
        $id = $this->pushJob('default', ['error' => 'earlier attempt']);
        $backend = new DatabaseQueueBackend($this->manager, $this->db);
        $job = $backend->claim('default');
        $this->assertNotNull($job);

        $this->assertTrue($backend->release($job, 300));

        $row = $this->row($id);
        $this->assertSame(QueueJob::STATUS_PENDING, $row['status']);
        $this->assertNull($row['reserved_at']);
        $this->assertSame('earlier attempt', $row['error']);
        $this->assertEqualsWithDelta(time() + 300, strtotime($row['available_at']), 2);
    }

    /**
     * @param callable(QueueJobManager, QueueJob): bool $finish
     */
    #[DataProvider('finishedJobProvider')]
    public function testAFinishedJobMatchesItsRowAndCountsNoFurtherAttempt(callable $finish, int $maxAttempts): void
    {
        $id = $this->pushJob('default', ['max_attempts' => $maxAttempts]);
        $job = $this->manager->claimNextJob('default');
        $this->assertNotNull($job);

        $this->assertTrue($finish($this->manager, $job));

        $row = $this->row($id);
        $this->assertSame(1, (int) $row['attempts']);
        $this->assertSame([
            'status' => $row['status'],
            'attempts' => 1,
            'available_at' => $row['available_at'],
            'reserved_at' => $row['reserved_at'],
            'completed_at' => $row['completed_at'],
            'failed_at' => $row['failed_at'],
            'error' => $row['error'],
        ], [
            'status' => $job->status,
            'attempts' => $job->attempts,
            'available_at' => $job->availableAt,
            'reserved_at' => $job->reservedAt,
            'completed_at' => $job->completedAt,
            'failed_at' => $job->failedAt,
            'error' => $job->error,
        ]);
    }

    /**
     * @return array<string, array{callable(QueueJobManager, QueueJob): bool, int}>
     */
    public static function finishedJobProvider(): array
    {
        $finish = self::finishProvider();

        return [
            'complete' => [...$finish['complete'], 3],
            'fail with attempts left' => [...$finish['fail'], 3],
            'fail on the last attempt' => [...$finish['fail'], 1],
            'release' => [...$finish['release'], 3],
        ];
    }

    public function testStatsCountOneQueueByStatus(): void
    {
        $counts = [
            QueueJob::STATUS_PENDING => 1,
            QueueJob::STATUS_PROCESSING => 2,
            QueueJob::STATUS_COMPLETED => 3,
            QueueJob::STATUS_FAILED => 4,
        ];
        foreach ($counts as $status => $count) {
            $this->pushJob('other', ['status' => $status]);
            for ($i = 0; $i < $count; $i++) {
                $this->pushJob('default', ['status' => $status]);
            }
        }

        $stats = (new DatabaseQueueBackend($this->manager, $this->db))->getStats('default');

        $this->assertEquals(new QueueStats(pending: 1, processing: 2, completed: 3, failed: 4), $stats);
        $this->assertSame(10, $stats->total());
    }

    /**
     * SUM() over no rows is NULL, not 0.
     */
    public function testStatsOfAnEmptyQueueAreZero(): void
    {
        $this->pushJob('other');

        $this->assertSame(
            ['pending' => 0, 'processing' => 0, 'completed' => 0, 'failed' => 0],
            $this->manager->getStats('default')
        );
    }

    /**
     * Age counts from when a job finished, and an unfinished job is never too old.
     */
    public function testPruneDeletesOnlyJobsThatFinishedBeforeTheCutoff(): void
    {
        $old = date('Y-m-d H:i:s', time() - 7200);
        $recent = date('Y-m-d H:i:s', time() - 1800);
        $completed = ['status' => QueueJob::STATUS_COMPLETED, 'created_at' => $old];
        $failed = ['status' => QueueJob::STATUS_FAILED, 'created_at' => $old];

        $this->pushJob('default', ['completed_at' => $old] + $completed);
        $this->pushJob('other', ['completed_at' => $old] + $completed);
        $this->pushJob('default', ['failed_at' => $old] + $failed);
        $kept = [
            $this->pushJob('default', ['completed_at' => $recent] + $completed),
            $this->pushJob('default', ['failed_at' => $recent] + $failed),
            $this->pushJob('default', ['created_at' => $old, 'available_at' => $old]),
            $this->pushTimedOutJob(['created_at' => $old, 'reserved_at' => $old]),
        ];

        $this->assertSame(3, (new DatabaseQueueBackend($this->manager, $this->db))->prune(3600));

        $left = $this->db->queryFirstColumn('SELECT id FROM queue_jobs ORDER BY id');
        $this->assertSame($kept, array_map(intval(...), $left));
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
        $this->assertSame([], $this->logger->records);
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
                // Providers run when the suite starts, long before the test may
                'reserved_at' => date('Y-m-d H:i:s', time() + 3600),
            ]],
        ];
    }

    public function testLosingAHigherPriorityReclaimStillYieldsAJob(): void
    {
        $urgent = $this->pushTimedOutJob();
        $pending = $this->pushJob('default', ['priority' => -10]);

        $rival = new QueueJobManager($this->db, new EntityFactory($this->db), $this->logger);
        $rivalJob = null;
        $this->beforeEachUpdate(function () use ($rival, &$rivalJob): void {
            $rivalJob ??= $rival->claimNextJob('default', 60);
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

    private function expireReservation(int $id): void
    {
        $this->db->update('queue_jobs', ['reserved_at' => date('Y-m-d H:i:s', time() - 600)], 'id = %i', $id);
    }

    /**
     * More than the lost claim races allowed per call, and ahead of other work.
     */
    private function pushExhaustedJobs(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $this->pushTimedOutJob(['attempts' => 3, 'priority' => 5]);
        }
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
            if ($this->inRival || preg_match('/^\s*UPDATE `?queue_jobs\b/', $args['query']) !== 1) {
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
