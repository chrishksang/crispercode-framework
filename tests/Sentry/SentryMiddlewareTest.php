<?php

declare(strict_types=1);

namespace Tests\CrisperCode\Sentry;

use CrisperCode\Sentry\SentryMiddleware;
use CrisperCode\Sentry\Tracing;
use PHPUnit\Framework\TestCase;
use Tests\CrisperCode\Support\RecordingTransport;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Sentry\ClientBuilder;
use Sentry\Event;
use Sentry\EventType;
use Sentry\State\Hub;
use Sentry\State\HubInterface;
use Sentry\State\Scope;
use Slim\CallableResolver;
use Slim\Exception\HttpException;
use Slim\Exception\HttpForbiddenException;
use Slim\Exception\HttpNotFoundException;
use Slim\Interfaces\RouteCollectorProxyInterface;
use Slim\Interfaces\RouteResolverInterface;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Routing\RouteCollector;
use Slim\Routing\RouteResolver;

class SentryMiddlewareTest extends TestCase
{
    private RecordingTransport $transport;

    private HubInterface $hub;

    protected function setUp(): void
    {
        $this->transport = new RecordingTransport();
        Tracing::drainPreRequest();

        $transport = $this->transport;

        $client = ClientBuilder::create([
            'dsn' => 'https://key@example.ingest.de.sentry.io/1',
            'traces_sample_rate' => 1.0,
            // Off so an event's exception list is exactly what the middleware
            // captured, with nothing the SDK's global error handlers added.
            'default_integrations' => false,
        ])->setTransport($transport)->getClient();

        $this->hub = new Hub($client);
    }

    private function unsampledHub(): HubInterface
    {
        $client = ClientBuilder::create([
            'dsn' => 'https://key@example.ingest.de.sentry.io/1',
            'traces_sample_rate' => 0.0,
            'default_integrations' => false,
        ])->setTransport(new RecordingTransport())->getClient();

        return new Hub($client);
    }

    private function request(string $method = 'GET', string $path = '/items/123'): ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest($method, 'http://localhost' . $path);
    }

    private function handlerReturning(int $status): RequestHandlerInterface
    {
        return new class ($status) implements RequestHandlerInterface {
            public function __construct(private int $status)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return (new ResponseFactory())->createResponse($this->status);
            }
        };
    }

    private function handlerThrowing(\Throwable $throwable): RequestHandlerInterface
    {
        return new class ($throwable) implements RequestHandlerInterface {
            public function __construct(private \Throwable $throwable)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                throw $this->throwable;
            }
        };
    }

    /** @return list<Event> */
    private function eventsOfType(EventType $type): array
    {
        return array_values(array_filter($this->transport->sent, static fn(Event $e): bool => $e->getType() === $type));
    }

    public function testPassesTheResponseThroughUntouched(): void
    {
        $response = (new SentryMiddleware($this->hub, ['/health'], measureSendCost: true))->process($this->request(), $this->handlerReturning(204));

        self::assertSame(204, $response->getStatusCode());
    }

    public function testCapturesAThrownException(): void
    {
        $middleware = new SentryMiddleware($this->hub, ['/health'], measureSendCost: true);

        try {
            $middleware->process($this->request(), $this->handlerThrowing(new \RuntimeException('boom')));
            self::fail('The middleware must not swallow the exception.');
        } catch (\RuntimeException) {
            // expected - asserted below
        }

        $errors = $this->eventsOfType(EventType::event());

        self::assertCount(1, $errors);
        self::assertSame('boom', $errors[0]->getExceptions()[0]->getValue());
    }

    public function testRethrowsTheOriginalThrowableUnchanged(): void
    {
        $thrown = new \RuntimeException('boom');

        try {
            (new SentryMiddleware($this->hub, ['/health'], measureSendCost: true))->process($this->request(), $this->handlerThrowing($thrown));
            self::fail('The middleware must re-throw.');
        } catch (\Throwable $caught) {
            self::assertSame($thrown, $caught);
        }
    }

    /** @return list<array{\Throwable}> */
    public static function clientErrors(): array
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', 'http://localhost/nope');

        return [
            [new HttpNotFoundException($request)],
            [new HttpForbiddenException($request)],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('clientErrors')]
    public function testDoesNotCaptureAClientError(\Throwable $clientError): void
    {
        try {
            (new SentryMiddleware($this->hub, ['/health'], measureSendCost: true))->process($this->request(), $this->handlerThrowing($clientError));
        } catch (\Throwable) {
            // re-thrown as always; the point is what was NOT sent
        }

        self::assertSame([], $this->eventsOfType(EventType::event()));
    }

    public function testDrainsPreRequestDataOnTheHealthcheckPath(): void
    {
        Tracing::recordPreRequest('worker.boot_ms', 12.345);

        (new SentryMiddleware($this->hub, ['/health'], measureSendCost: true))->process(
            $this->request('GET', '/health'),
            $this->handlerReturning(200)
        );

        self::assertSame([], Tracing::drainPreRequest());
    }

    public function testAttachesPreRequestDataToTracedTransactions(): void
    {
        Tracing::recordPreRequest('worker.boot_ms', 12.345);
        Tracing::recordPreRequest('session.start_ms', 3.21);

        (new SentryMiddleware($this->hub, ['/health'], measureSendCost: true))->process($this->request(), $this->handlerReturning(200));

        $transaction = $this->eventsOfType(EventType::transaction())[0];
        $contexts = $transaction->getContexts();

        self::assertArrayHasKey('trace', $contexts);
        $trace = $contexts['trace'];
        self::assertArrayHasKey('data', $trace);
        self::assertSame(12.345, $trace['data']['worker.boot_ms']);
        self::assertSame(3.21, $trace['data']['session.start_ms']);
    }

    public function testTagsTracedTransactionsWithThePreRequestTimings(): void
    {
        Tracing::recordPreRequest('worker.boot_ms', 12.345);
        Tracing::recordPreRequest('session.start_ms', 3.21);

        (new SentryMiddleware($this->hub, ['/health'], measureSendCost: true))->process($this->request(), $this->handlerReturning(200));

        $tags = $this->eventsOfType(EventType::transaction())[0]->getTags();

        self::assertSame('12', $tags['worker.boot_ms']);
        self::assertSame('3', $tags['session.start_ms']);
    }

    public function testDoesNotTagATransactionWithTimingsNobodyRecorded(): void
    {
        (new SentryMiddleware($this->hub, ['/health'], measureSendCost: true))->process($this->request(), $this->handlerReturning(200));

        $tags = $this->eventsOfType(EventType::transaction())[0]->getTags();

        self::assertArrayNotHasKey('worker.boot_ms', $tags);
        self::assertArrayNotHasKey('session.start_ms', $tags);
    }

    public function testRecordsWhatFinishingTheTransactionCost(): void
    {
        (new SentryMiddleware($this->hub, ['/health'], measureSendCost: true))->process($this->request(), $this->handlerReturning(200));

        $recorded = Tracing::drainPreRequest();

        self::assertArrayHasKey('sentry.transaction_send_ms', $recorded);
        self::assertGreaterThanOrEqual(0.0, $recorded['sentry.transaction_send_ms']);
    }

    public function testTheSendCostLandsOnTheFollowingTransaction(): void
    {
        $middleware = new SentryMiddleware($this->hub, ['/health'], measureSendCost: true);
        $middleware->process($this->request(), $this->handlerReturning(200));
        $middleware->process($this->request(), $this->handlerReturning(200));

        $transactions = $this->eventsOfType(EventType::transaction());
        $first = $transactions[0]->getContexts()['trace'];
        $second = $transactions[1]->getContexts()['trace'];

        // Not on the transaction that paid it: it is not measured until that
        // transaction has already been handed to the transport.
        self::assertArrayNotHasKey('sentry.transaction_send_ms', $first['data'] ?? []);
        self::assertArrayHasKey('sentry.transaction_send_ms', $second['data']);
    }

    public function testHandsPreRequestDataBackWhenTheTransactionIsNotSampled(): void
    {
        Tracing::recordPreRequest('worker.boot_ms', 12.345);

        (new SentryMiddleware($this->unsampledHub(), ['/health'], measureSendCost: true))->process(
            $this->request(),
            $this->handlerReturning(200)
        );

        self::assertSame(['worker.boot_ms' => 12.345], Tracing::drainPreRequest());
    }

    public function testRecordsNoSendCostWhenTheTransactionIsNotSampled(): void
    {
        Tracing::recordPreRequest('sentry.transaction_send_ms', 42.0);

        (new SentryMiddleware($this->unsampledHub(), ['/health'], measureSendCost: true))->process(
            $this->request(),
            $this->handlerReturning(200)
        );

        self::assertSame(['sentry.transaction_send_ms' => 42.0], Tracing::drainPreRequest());
    }

    public function testRecordsNoSendCostOnTheHealthcheckPath(): void
    {
        (new SentryMiddleware($this->hub, ['/health'], measureSendCost: true))->process(
            $this->request('GET', '/health'),
            $this->handlerReturning(200)
        );

        self::assertArrayNotHasKey('sentry.transaction_send_ms', Tracing::drainPreRequest());
    }

    public function testStillCapturesAServerSideHttpException(): void
    {
        $request = $this->request();

        try {
            (new SentryMiddleware($this->hub, ['/health'], measureSendCost: true))->process(
                $request,
                $this->handlerThrowing(new \Slim\Exception\HttpInternalServerErrorException($request))
            );
        } catch (\Throwable) {
            // re-thrown as always
        }

        self::assertCount(1, $this->eventsOfType(EventType::event()));
    }

    public function testFinishesATransactionForASuccessfulRequest(): void
    {
        (new SentryMiddleware($this->hub, ['/health'], measureSendCost: true))->process($this->request('GET', '/items/123'), $this->handlerReturning(200));

        $transactions = $this->eventsOfType(EventType::transaction());

        self::assertCount(1, $transactions);
        self::assertSame('GET /items/123', $transactions[0]->getTransaction());
    }

    public function testFinishesTheTransactionEvenWhenTheRequestBlewUp(): void
    {
        try {
            (new SentryMiddleware($this->hub, ['/health'], measureSendCost: true))->process(
                $this->request(),
                $this->handlerThrowing(new \RuntimeException('boom'))
            );
        } catch (\Throwable) {
            // re-thrown as always
        }

        self::assertCount(1, $this->eventsOfType(EventType::transaction()));
    }

    public function testDoesNotOpenATransactionForTheHealthcheck(): void
    {
        (new SentryMiddleware($this->hub, ['/health'], measureSendCost: true))->process(
            $this->request('GET', '/health'),
            $this->handlerReturning(200)
        );

        self::assertSame([], $this->eventsOfType(EventType::transaction()));
    }

    public function testStillReportsAnExceptionRaisedOnAnUntracedPath(): void
    {
        try {
            (new SentryMiddleware($this->hub, ['/health'], measureSendCost: true))->process(
                $this->request('GET', '/health'),
                $this->handlerThrowing(new \RuntimeException('the database is gone'))
            );
        } catch (\Throwable) {
            // re-thrown as always
        }

        $errors = $this->eventsOfType(EventType::event());

        self::assertCount(1, $errors);
        self::assertSame('the database is gone', $errors[0]->getExceptions()[0]->getValue());
    }

    public function testPassesTheHealthcheckResponseThroughUntouched(): void
    {
        $response = (new SentryMiddleware($this->hub, ['/health'], measureSendCost: true))->process(
            $this->request('GET', '/health'),
            $this->handlerReturning(200)
        );

        self::assertSame(200, $response->getStatusCode());
    }

    public function testIsInertWhenNoClientIsBound(): void
    {
        $response = (new SentryMiddleware(new Hub()))->process($this->request(), $this->handlerReturning(200));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame([], $this->transport->sent);
    }

    public function testEveryPathIsTracedUnlessToldOtherwise(): void
    {
        (new SentryMiddleware($this->hub))->process($this->request('GET', '/health'), $this->handlerReturning(200));

        self::assertCount(1, $this->transport->sent);
    }

    public function testAClientErrorIsNotRecordedAsAFailedTransaction(): void
    {
        try {
            (new SentryMiddleware($this->hub))->process(
                $this->request(),
                $this->handlerThrowing(new HttpNotFoundException($this->request()))
            );
        } catch (HttpNotFoundException) {
            // expected
        }

        $trace = $this->eventsOfType(EventType::transaction())[0]->getContexts()['trace'];

        self::assertSame('not_found', $trace['status']);
        self::assertSame(404, $trace['data']['http.response.status_code']);
    }

    public function testAnHttpExceptionWithNoStatusIsReportedAsAFault(): void
    {
        try {
            (new SentryMiddleware($this->hub))->process(
                $this->request(),
                $this->handlerThrowing(new HttpException($this->request(), 'upstream failed'))
            );
        } catch (HttpException) {
            // expected
        }

        self::assertCount(1, $this->eventsOfType(EventType::event()));
    }

    public function testOneRequestsScopeDoesNotReachTheNextRequestsErrors(): void
    {
        $middleware = new SentryMiddleware($this->hub);
        $hub = $this->hub;

        $tagging = new class ($hub) implements RequestHandlerInterface {
            public function __construct(private HubInterface $hub)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->hub->configureScope(static function (Scope $scope): void {
                    $scope->setTag('from', 'first-request');
                });

                return (new ResponseFactory())->createResponse(200);
            }
        };

        $middleware->process($this->request(), $tagging);

        try {
            $middleware->process($this->request(), $this->handlerThrowing(new \RuntimeException('boom')));
        } catch (\RuntimeException) {
            // expected
        }

        self::assertArrayNotHasKey('from', $this->eventsOfType(EventType::event())[0]->getTags());
    }

    public function testTheSendCostIsNotMeasuredUnlessAskedFor(): void
    {
        (new SentryMiddleware($this->hub))->process($this->request(), $this->handlerReturning(200));

        self::assertSame([], Tracing::drainPreRequest());
    }

    private function routes(): RouteResolverInterface
    {
        $collector = new RouteCollector(new ResponseFactory(), new CallableResolver());
        $noop = static fn(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface => $response;
        $collector->group('/items', static function (RouteCollectorProxyInterface $group) use ($noop): void {
            $group->get('/{id}', $noop);
        });

        return new RouteResolver($collector);
    }

    public function testAMatchedRouteNamesTheTransactionByItsPattern(): void
    {
        (new SentryMiddleware($this->hub, routeResolver: $this->routes()))
            ->process($this->request('GET', '/items/123'), $this->handlerReturning(200));

        $transaction = $this->eventsOfType(EventType::transaction())[0];

        self::assertSame('GET /items/{id}', $transaction->getTransaction());
        self::assertSame('route', (string) $transaction->getSdkMetadata('transaction_metadata')->getSource());
    }

    public function testAPathWithNoRouteKeepsItsRawName(): void
    {
        (new SentryMiddleware($this->hub, routeResolver: $this->routes()))
            ->process($this->request('GET', '/nothing/here'), $this->handlerReturning(404));

        $transaction = $this->eventsOfType(EventType::transaction())[0];

        self::assertSame('GET /nothing/here', $transaction->getTransaction());
        self::assertSame('url', (string) $transaction->getSdkMetadata('transaction_metadata')->getSource());
    }

    public function testAMethodTheRouteDoesNotAllowKeepsItsRawName(): void
    {
        (new SentryMiddleware($this->hub, routeResolver: $this->routes()))
            ->process($this->request('DELETE', '/items/123'), $this->handlerReturning(405));

        self::assertSame('DELETE /items/123', $this->eventsOfType(EventType::transaction())[0]->getTransaction());
    }

    public function testAResolverThatThrowsLeavesTheRequestAlone(): void
    {
        $resolver = $this->createStub(RouteResolverInterface::class);
        $resolver->method('computeRoutingResults')->willThrowException(new \RuntimeException('router broke'));

        $response = (new SentryMiddleware($this->hub, routeResolver: $resolver))
            ->process($this->request('GET', '/items/123'), $this->handlerReturning(200));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('GET /items/123', $this->eventsOfType(EventType::transaction())[0]->getTransaction());
    }
}
