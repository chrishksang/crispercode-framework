<?php

declare(strict_types=1);

namespace Tests\CrisperCode\Sentry;

use CrisperCode\Sentry\Tracing;
use PHPUnit\Framework\TestCase;
use Sentry\ClientBuilder;
use Sentry\Event;
use Sentry\EventType;
use Sentry\SentrySdk;
use Sentry\State\Hub;
use Sentry\State\HubInterface;
use Sentry\Tracing\Span;
use Sentry\Tracing\TransactionContext;
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;
use Sentry\Transport\TransportInterface;

class TracingTest extends TestCase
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

    /** @return list<array<string, mixed>> */
    private function spansOfLastTransaction(): array
    {
        return array_map(
            static fn(Span $span): array => [
                'op' => $span->getOp(),
                'description' => $span->getDescription(),
                'duration' => ($span->getEndTimestamp() ?? 0.0) - $span->getStartTimestamp(),
            ],
            $this->rawSpansOfLastTransaction()
        );
    }

    /** @return list<Span> */
    private function rawSpansOfLastTransaction(): array
    {
        $transactions = array_values(array_filter(
            $this->sent,
            static fn(Event $e): bool => $e->getType() === EventType::transaction()
        ));

        self::assertCount(1, $transactions, 'expected exactly one transaction to have been sent');

        return $transactions[0]->getSpans();
    }

    // --- transaction() -----------------------------------------------------

    /** A declared return type, so static analysis does not treat the calling closure as never returning. */
    private static function boom(string $message): string
    {
        throw new \RuntimeException($message);
    }

    public function testTransactionReturnsWhatTheBodyReturns(): void
    {
        self::assertSame('done', Tracing::transaction('a-job', 'queue.process', static fn(): string => 'done'));
    }

    public function testTransactionIsSentWithItsName(): void
    {
        Tracing::transaction('reports:build-report', 'queue.process', static fn(): int => 1);

        $transactions = array_filter($this->sent, static fn(Event $e): bool => $e->getType() === EventType::transaction());

        self::assertCount(1, $transactions);
        self::assertSame('reports:build-report', reset($transactions)->getTransaction());
    }

    public function testTransactionIsStillSentWhenTheBodyThrows(): void
    {
        try {
            Tracing::transaction('a-job', 'queue.process', static function (): void {
                self::boom('boom');
            });
            self::fail('Tracing::transaction must not swallow the exception.');
        } catch (\RuntimeException $e) {
            self::assertSame('boom', $e->getMessage());
        }

        self::assertCount(1, array_filter($this->sent, static fn(Event $e): bool => $e->getType() === EventType::transaction()));
    }

    public function testTransactionLeavesTheHubAsItFoundIt(): void
    {
        $before = SentrySdk::getCurrentHub()->getSpan();

        Tracing::transaction('a-job', 'queue.process', static fn(): int => 1);

        self::assertSame($before, SentrySdk::getCurrentHub()->getSpan());
    }

    // --- span() ------------------------------------------------------------

    public function testSpanReturnsWhatTheBodyReturns(): void
    {
        self::assertSame(
            'rendered',
            Tracing::transaction('a-request', 'http.server', static fn(): string => Tracing::span(
                'view.render',
                'home/index.twig',
                static fn(): string => 'rendered'
            ))
        );
    }

    public function testSpanIsRecordedWithItsOpAndDescription(): void
    {
        Tracing::transaction('a-request', 'http.server', static function (): void {
            Tracing::span('view.render', 'home/index.twig', static fn(): null => null);
        });

        $spans = $this->spansOfLastTransaction();

        self::assertCount(1, $spans);
        self::assertSame('view.render', $spans[0]['op']);
        self::assertSame('home/index.twig', $spans[0]['description']);
    }

    public function testSpanIsStillRecordedWhenTheBodyThrows(): void
    {
        try {
            Tracing::transaction('a-request', 'http.server', static function (): void {
                Tracing::span('view.render', 'boom.twig', static function (): void {
                    self::boom('boom');
                });
            });
            self::fail('Tracing::span must not swallow the exception.');
        } catch (\RuntimeException) {
            // expected
        }

        self::assertSame('boom.twig', $this->spansOfLastTransaction()[0]['description']);
    }

    public function testSpanRestoresThePreviousSpanOnTheHub(): void
    {
        Tracing::transaction('a-request', 'http.server', static function (): void {
            $before = SentrySdk::getCurrentHub()->getSpan();

            Tracing::span('middleware.stack', 'RequestStateMiddleware', static fn(): null => null);

            self::assertSame($before, SentrySdk::getCurrentHub()->getSpan());
        });
    }

    public function testSpanRunsTheBodyWithNoTransactionOpen(): void
    {
        $ran = false;

        Tracing::span('view.render', 'x.twig', static function () use (&$ran): null {
            $ran = true;

            return null;
        });

        self::assertTrue($ran);
    }

    // --- pre-request timings ------------------------------------------------

    public function testDrainPreRequestHandsBackWhatWasRecorded(): void
    {
        Tracing::drainPreRequest();

        Tracing::recordPreRequest('session.start_ms', 1.5);
        Tracing::recordPreRequest('worker.boot_ms', 42.0);

        self::assertSame(
            ['session.start_ms' => 1.5, 'worker.boot_ms' => 42.0],
            Tracing::drainPreRequest()
        );
    }

    public function testDrainPreRequestClearsSoAOncePerWorkerCostIsReportedOnce(): void
    {
        Tracing::drainPreRequest();
        Tracing::recordPreRequest('worker.boot_ms', 42.0);

        self::assertSame(['worker.boot_ms' => 42.0], Tracing::drainPreRequest());
        self::assertSame([], Tracing::drainPreRequest());
    }

    // --- http() ------------------------------------------------------------

    public function testHttpReturnsWhatTheRequestReturns(): void
    {
        $result = Tracing::transaction('a-job', 'queue.process', static fn(): string => Tracing::http(
            'GET',
            'https://example.test/thing',
            static fn(?Span $span): string => 'body'
        ));

        self::assertSame('body', $result);
    }

    public function testHttpRecordsAChildSpan(): void
    {
        Tracing::transaction('a-job', 'queue.process', static fn(): string => Tracing::http(
            'POST',
            'https://openrouter.ai/api/v1/chat/completions',
            static fn(?Span $span): string => 'body'
        ));

        self::assertContains(
            ['op' => 'http.client', 'description' => 'POST https://openrouter.ai/api/v1/chat/completions', 'duration' => 0.0],
            array_map(
                static fn(array $s): array => [...$s, 'duration' => 0.0],
                $this->spansOfLastTransaction()
            )
        );
    }

    public function testHttpHandsTheSpanToTheRequest(): void
    {
        Tracing::transaction('a-job', 'queue.process', static fn(): string => Tracing::http(
            'GET',
            'https://example.test/thing',
            static function (?Span $span): string {
                self::assertInstanceOf(Span::class, $span);
                $span->setHttpStatus(503);

                return 'body';
            }
        ));

        self::assertCount(1, $this->spansOfLastTransaction());
    }

    /** @return list<array{string, string}> */
    public static function urlsToScrub(): array
    {
        return [
            ['https://api.tickerapp.net/disclosures?key=secret&page=2', 'https://api.tickerapp.net/disclosures'],
            ['https://user:pass@example.test/thing', 'https://example.test/thing'],
            ['https://example.test/thing#fragment', 'https://example.test/thing'],
            ['https://example.test/thing', 'https://example.test/thing'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('urlsToScrub')]
    public function testHttpDescribesAUrlWithoutItsQueryOrCredentials(string $url, string $expected): void
    {
        Tracing::transaction('a-job', 'queue.process', static fn(): string => Tracing::http(
            'GET',
            $url,
            static fn(?Span $span): string => 'body'
        ));

        self::assertSame('GET ' . $expected, $this->spansOfLastTransaction()[0]['description']);
    }

    public function testHttpFinishesItsSpanWhenTheRequestThrows(): void
    {
        try {
            Tracing::transaction('a-job', 'queue.process', static fn(): string => Tracing::http(
                'GET',
                'https://example.test/thing',
                static function (?Span $span): string {
                    return self::boom('transport blew up');
                }
            ));
        } catch (\RuntimeException) {
            // the transaction still has to carry the span that failed
        }

        self::assertCount(1, $this->spansOfLastTransaction());
    }

    public function testHttpRunsTheRequestWithNoTransactionOpen(): void
    {
        $ran = false;

        $result = Tracing::http('GET', 'https://example.test/thing', static function (?Span $span) use (&$ran): string {
            $ran = true;
            self::assertNull($span);

            return 'body';
        });

        self::assertTrue($ran);
        self::assertSame('body', $result);
        self::assertSame([], $this->sent);
    }

    // --- recordQuery() -----------------------------------------------------

    public function testRecordQueryAddsASpanOfTheGivenDuration(): void
    {
        $startedAt = microtime(true) - 0.0125;

        Tracing::transaction('a-job', 'queue.process', static function () use ($startedAt): void {
            Tracing::recordQuery('SELECT * FROM items WHERE id = ?', $startedAt, 1);
        });

        $spans = $this->spansOfLastTransaction();

        self::assertCount(1, $spans);
        self::assertSame('db.sql.query', $spans[0]['op']);
        self::assertSame('SELECT * FROM items WHERE id = ?', $spans[0]['description']);
        self::assertGreaterThanOrEqual(0.0125, $spans[0]['duration']);
        // Generous, but a query span must never look like it took seconds.
        self::assertLessThan(2.0, $spans[0]['duration']);
    }

    public function testRecordQueryDoesNothingWithNoTransactionOpen(): void
    {
        Tracing::recordQuery('SELECT 1', microtime(true), 1);

        self::assertSame([], $this->sent);
    }

    public function testRecordQueryRecordsExecuteMsAndRowCountAsSpanData(): void
    {
        Tracing::transaction('a-job', 'queue.process', static function (): void {
            Tracing::recordQuery('SELECT * FROM items WHERE id = ?', microtime(true) - 0.01, 3, 7.2519);
        });

        $spans = $this->rawSpansOfLastTransaction();

        self::assertCount(1, $spans);
        // Rounded to 3dp, same as recordPreRequest() - nobody reads the
        // sixth decimal of a millisecond.
        self::assertSame(['db.result.rows' => 3, 'db.execute_ms' => 7.252], $spans[0]->getData());
    }
}
