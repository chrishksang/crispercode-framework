<?php

declare(strict_types=1);

namespace Tests\CrisperCode\Sentry;

use CrisperCode\Sentry\QueryTracing;
use CrisperCode\Sentry\Tracing;
use MeekroDB;
use MeekroDBException;
use Pdo\Sqlite;
use PHPUnit\Framework\TestCase;
use Sentry\ClientBuilder;
use Sentry\Event;
use Sentry\EventType;
use Sentry\SentrySdk;
use Sentry\State\Hub;
use Sentry\State\HubInterface;
use Sentry\Tracing\Span;
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;
use Sentry\Transport\TransportInterface;

class QueryTracingTest extends TestCase
{
    /** @var list<Event> */
    private array $sent = [];

    private HubInterface $originalHub;

    protected function setUp(): void
    {
        $this->sent = [];
        $this->originalHub = SentrySdk::getCurrentHub();

        $transport = new class ($this->sent) implements TransportInterface {
            /** @param list<Event> $sent */
            public function __construct(private array &$sent)
            {
            }

            public function send(Event $event): Result
            {
                $this->sent[] = $event;

                return new Result(ResultStatus::success(), $event);
            }

            public function close(?int $timeout = null): Result
            {
                return new Result(ResultStatus::success());
            }
        };

        SentrySdk::setCurrentHub(new Hub(
            ClientBuilder::create([
                'dsn' => 'https://key@example.ingest.de.sentry.io/1',
                'traces_sample_rate' => 1.0,
                'default_integrations' => false,
            ])->setTransport($transport)->getClient()
        ));
    }

    protected function tearDown(): void
    {
        SentrySdk::setCurrentHub($this->originalHub);
        // Static, and so shared with every other test class in the suite.
        Tracing::drainPreRequest();
    }

    /** @return list<Span> */
    private function spansOfLastTransaction(): array
    {
        $transactions = array_values(array_filter(
            $this->sent,
            static fn(Event $e): bool => $e->getType() === EventType::transaction()
        ));

        self::assertCount(1, $transactions, 'expected exactly one transaction to have been sent');

        return $transactions[0]->getSpans();
    }

    private function seededDb(int $rowCount, int $sleepMicroseconds): MeekroDB
    {
        $pdo = new Sqlite('sqlite::memory:');
        $pdo->createFunction(
            'slow_row',
            static function (int $value) use ($sleepMicroseconds): int {
                usleep($sleepMicroseconds);

                return $value;
            },
            1
        );

        $db = new MeekroDB('sqlite::memory:');
        $db->reconnect_after = 0;
        $db->internal_pdo = $pdo;

        $db->query('CREATE TABLE seed (id INTEGER)');
        for ($i = 1; $i <= $rowCount; $i++) {
            $db->query('INSERT INTO seed (id) VALUES (' . $i . ')');
        }

        return $db;
    }

    public function testSpanCoversTheRowFetchNotJustExecute(): void
    {
        $rowCount = 10;
        $sleepMicrosecondsPerRow = 5_000;
        $db = $this->seededDb($rowCount, $sleepMicrosecondsPerRow);

        QueryTracing::install($db);

        Tracing::transaction('a-job', 'queue.process', static function () use ($db): void {
            $db->query('SELECT slow_row(id) AS x FROM seed');
        });

        $spans = $this->spansOfLastTransaction();

        self::assertCount(1, $spans);
        self::assertSame('db.sql.query', $spans[0]->getOp());

        $duration = ($spans[0]->getEndTimestamp() ?? 0.0) - $spans[0]->getStartTimestamp();
        $executeMs = $spans[0]->getData('db.execute_ms');

        self::assertIsFloat($executeMs);
        self::assertSame($rowCount, $spans[0]->getData('db.result.rows'));

        // 10 rows x 5ms = 50ms of sleep that can only have happened during
        // the fetch loop. Asserting against roughly 80% of that, not all of
        // it, keeps this from flaking on a loaded CI box while still failing
        // hard if the fetch loop is not being timed at all (duration would
        // then sit near zero).
        self::assertGreaterThanOrEqual(0.04, $duration);
        // The execute/fetch split: execute() alone cannot see the sleeps, so
        // it must read as clearly smaller than the span that wraps both.
        self::assertLessThan($duration / 2, $executeMs / 1000);
    }

    public function testAFailedQueryDoesNotLendItsStartTimeToTheNextOne(): void
    {
        $db = new MeekroDB('sqlite::memory:');
        $db->reconnect_after = 0;
        $db->query('CREATE TABLE seed (id INTEGER)');

        QueryTracing::install($db);

        Tracing::transaction('a-job', 'queue.process', static function () use ($db): void {
            try {
                $db->query('SELECT * FROM no_such_table');
                self::fail('expected the invalid query to throw a MeekroDBException');
            } catch (MeekroDBException) {
                // expected - the point is what happens to the query after this
            }

            $db->query('SELECT * FROM seed');
        });

        $spans = $this->spansOfLastTransaction();

        self::assertCount(2, $spans);
        self::assertSame('SELECT * FROM seed', $spans[1]->getDescription());

        // Milliseconds is what a SELECT off an empty in-memory table costs;
        // a span stretched back over the failed query would read far longer.
        self::assertLessThan(1.0, $this->durationOf($spans[1]));
    }

    public function testAQueryThatFailsMidFetchDoesNotDisturbTheNextOne(): void
    {
        $pdo = new Sqlite('sqlite::memory:');
        $pdo->createFunction(
            'boom_after_two',
            static function (int $value): int {
                if ($value > 2) {
                    throw new \RuntimeException('row ' . $value . ' could not be produced');
                }

                return $value;
            },
            1
        );

        $db = new MeekroDB('sqlite::memory:');
        $db->reconnect_after = 0;
        $db->internal_pdo = $pdo;

        $db->query('CREATE TABLE seed (id INTEGER)');
        for ($i = 1; $i <= 5; $i++) {
            $db->query('INSERT INTO seed (id) VALUES (' . $i . ')');
        }

        QueryTracing::install($db);

        $startOfSecondQuery = 0.0;

        Tracing::transaction('a-job', 'queue.process', static function () use ($db, &$startOfSecondQuery): void {
            try {
                $db->query('SELECT boom_after_two(id) FROM seed ORDER BY id');
                self::fail('expected the query to throw while fetching row 3');
            } catch (\RuntimeException) {
                // expected: the exception comes from the row, mid-fetch
            }

            $startOfSecondQuery = microtime(true);
            $db->query('SELECT * FROM seed');
        });

        $spans = $this->spansOfLastTransaction();

        // One span, not two: the query that died mid-fetch never reached
        // post_run, so it has none - the span it would have had is the price
        // of not touching MeekroDB itself.
        self::assertCount(1, $spans);
        self::assertSame('SELECT * FROM seed', $spans[0]->getDescription());
        self::assertGreaterThanOrEqual($startOfSecondQuery, $spans[0]->getStartTimestamp());
        self::assertLessThan(1.0, $this->durationOf($spans[0]));
    }

    private function durationOf(Span $span): float
    {
        return ($span->getEndTimestamp() ?? 0.0) - $span->getStartTimestamp();
    }
}
