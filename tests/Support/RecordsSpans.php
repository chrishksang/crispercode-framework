<?php

declare(strict_types=1);

namespace Tests\CrisperCode\Support;

use CrisperCode\Sentry\Tracing;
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

trait RecordsSpans
{
    /** @var list<Event> */
    private array $sentEvents = [];

    private ?HubInterface $hubBeforeSpanCapture = null;

    private function captureSpans(): void
    {
        $this->sentEvents = [];
        $this->hubBeforeSpanCapture = SentrySdk::getCurrentHub();

        $transport = new class ($this->sentEvents) implements TransportInterface {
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

    private function releaseSpanCapture(): void
    {
        if ($this->hubBeforeSpanCapture instanceof HubInterface) {
            SentrySdk::setCurrentHub($this->hubBeforeSpanCapture);
            $this->hubBeforeSpanCapture = null;
        }
    }

    /**
     * @param \Closure(): mixed $body
     * @return list<array{op: string, description: string}>
     */
    private function spansRecordedBy(\Closure $body): array
    {
        $before = count($this->sentEvents);

        Tracing::transaction('a-request', 'http.server', $body);

        $transactions = array_values(array_filter(
            array_slice($this->sentEvents, $before),
            static fn(Event $e): bool => $e->getType() === EventType::transaction()
        ));

        if (count($transactions) !== 1) {
            throw new \RuntimeException('expected exactly one transaction to have been sent');
        }

        return array_map(
            static fn(Span $span): array => [
                'op' => (string) $span->getOp(),
                'description' => (string) $span->getDescription(),
            ],
            $transactions[0]->getSpans()
        );
    }

    /**
     * @param \Closure(): mixed $body
     * @return list<string>
     */
    private function spanDescriptionsOfOp(string $op, \Closure $body): array
    {
        return array_values(array_map(
            static fn(array $span): string => $span['description'],
            array_filter($this->spansRecordedBy($body), static fn(array $span): bool => $span['op'] === $op)
        ));
    }
}
