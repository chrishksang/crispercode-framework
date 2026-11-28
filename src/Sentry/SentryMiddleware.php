<?php

declare(strict_types=1);

namespace CrisperCode\Sentry;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Sentry\ClientInterface;
use Sentry\State\HubInterface;
use Sentry\Tracing\SpanStatus;
use Sentry\Tracing\Transaction;
use Sentry\Tracing\TransactionContext;
use Sentry\Tracing\TransactionSource;
use Slim\Exception\HttpException;
use Slim\Interfaces\RouteResolverInterface;
use Slim\Routing\RoutingResults;

/**
 * Reports uncaught request exceptions and opens the request's transaction.
 *
 * Add it directly inside Slim's ErrorMiddleware: that middleware turns every
 * Throwable into a response, so a layer outside it never sees one. This one
 * catches, reports and re-throws.
 */
final readonly class SentryMiddleware implements MiddlewareInterface
{
    /**
     * @param list<string>            $untracedPaths   exact paths that get no transaction, such as a polled
     *                                                 healthcheck; their exceptions are still reported
     * @param ?RouteResolverInterface $routeResolver   names transactions by route pattern (`GET /notes/{id}`)
     *                                                 instead of raw path; pass `$app->getRouteResolver()`
     * @param bool                    $measureSendCost records what sending each sampled transaction cost as
     *                                                 `sentry.transaction_send_ms` on the next one
     */
    public function __construct(
        private HubInterface $hub,
        private array $untracedPaths = [],
        private ?RouteResolverInterface $routeResolver = null,
        private bool $measureSendCost = false,
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        // A scope per request: under worker mode the hub outlives the request,
        // and one request's context must not ride along on the next one's errors.
        $this->hub->pushScope();

        try {
            return $this->handle($request, $handler);
        } finally {
            $this->hub->popScope();
        }
    }

    private function handle(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        // Drained even on an untraced path, so a once-per-worker measurement
        // cannot attach itself to a later request.
        $preRequest = Tracing::drainPreRequest();

        // No client means no DSN: skip building a transaction nothing will send.
        if (
            !$this->hub->getClient() instanceof ClientInterface
            || in_array($request->getUri()->getPath(), $this->untracedPaths, true)
        ) {
            return $this->reportingOnly($request, $handler);
        }

        // Opened under the raw path: this runs before routing.
        $transaction = $this->hub->startTransaction(
            TransactionContext::make()
                ->setName($request->getMethod() . ' ' . $request->getUri()->getPath())
                ->setSource(TransactionSource::url())
                ->setOp('http.server')
        );

        if ($transaction->getSampled() === true) {
            $this->nameByRoute($transaction, $request);
        }

        if ($preRequest !== []) {
            if ($transaction->getSampled() === true) {
                // Tags as well as data, because only tags can be filtered on.
                $transaction->setData($preRequest);
                $transaction->setTags(array_map(
                    static fn(float $milliseconds): string => (string) (int) round($milliseconds),
                    $preRequest
                ));
            } else {
                // An unsampled transaction is dropped whole; keep the values for the next one.
                foreach ($preRequest as $key => $milliseconds) {
                    Tracing::recordPreRequest($key, $milliseconds);
                }
            }
        }

        $this->hub->setSpan($transaction);

        try {
            $response = $handler->handle($request);
            $transaction->setHttpStatus($response->getStatusCode());

            return $response;
        } catch (\Throwable $e) {
            if ($this->isServerFault($e)) {
                $this->hub->captureException($e);
                $transaction->setStatus(SpanStatus::internalError());
            } else {
                $transaction->setHttpStatus($e->getCode());
            }

            throw $e;
        } finally {
            $this->finishAndMeasure($transaction);
        }
    }

    /**
     * Without this every id in a URL makes its own transaction name. A path
     * that matches no route keeps its raw name.
     */
    private function nameByRoute(Transaction $transaction, ServerRequestInterface $request): void
    {
        if (!$this->routeResolver instanceof RouteResolverInterface) {
            return;
        }

        try {
            $results = $this->routeResolver->computeRoutingResults(
                $request->getUri()->getPath(),
                $request->getMethod()
            );
            $identifier = $results->getRouteIdentifier();

            if ($results->getRouteStatus() !== RoutingResults::FOUND || $identifier === null) {
                return;
            }

            $pattern = $this->routeResolver->resolveRoute($identifier)->getPattern();
        } catch (\Throwable) {
            return;
        }

        $transaction->setName($request->getMethod() . ' ' . $pattern);
        $transaction->getMetadata()->setSource(TransactionSource::route());
    }

    /**
     * finish() sends a sampled transaction synchronously. The cost is only
     * known afterwards, so it is reported on the next sampled transaction.
     */
    private function finishAndMeasure(Transaction $transaction): void
    {
        $sampled = $transaction->getSampled() === true;

        $startedAt = microtime(true);
        $transaction->finish();

        if ($sampled && $this->measureSendCost) {
            Tracing::recordPreRequest('sentry.transaction_send_ms', (microtime(true) - $startedAt) * 1000);
        }
    }

    private function reportingOnly(
        ServerRequestInterface $request,
        RequestHandlerInterface $handler
    ): ResponseInterface {
        try {
            return $handler->handle($request);
        } catch (\Throwable $e) {
            if ($this->isServerFault($e)) {
                $this->hub->captureException($e);
            }

            throw $e;
        }
    }

    /** A 4xx is a fact about the request, not a fault. Anything else, including an HttpException with no code, is ours. */
    private function isServerFault(\Throwable $throwable): bool
    {
        return !$throwable instanceof HttpException
            || $throwable->getCode() < 400
            || $throwable->getCode() >= 500;
    }
}
