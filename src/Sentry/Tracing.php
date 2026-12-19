<?php

declare(strict_types=1);

namespace CrisperCode\Sentry;

use Sentry\SentrySdk;
use Sentry\Tracing\Span;
use Sentry\Tracing\SpanContext;
use Sentry\Tracing\SpanStatus;
use Sentry\Tracing\TransactionContext;
use Sentry\Tracing\TransactionSource;

/**
 * Tracing helpers. Each is inert unless a sampled transaction is open.
 *
 * Static, on the SDK's current isolation scope, so callers such as database hooks and HTTP
 * clients need no Sentry dependency in their constructors.
 */
final class Tracing
{
    /**
     * Durations measured before the request's transaction existed.
     *
     * @var array<string, float>
     */
    private static array $preRequestMs = [];

    /**
     * Runs $body inside a transaction. For console commands and queue jobs,
     * which have no middleware to open one.
     *
     * @template T
     *
     * @param \Closure(): T $body
     *
     * @return T
     */
    public static function transaction(string $name, string $op, \Closure $body): mixed
    {
        $scope = SentrySdk::getIsolationScope();

        $transaction = \Sentry\startTransaction(
            TransactionContext::make()
                ->setName($name)
                ->setSource(TransactionSource::task())
                ->setOp($op)
        );

        $previousSpan = $scope->getSpan();
        $scope->setSpan($transaction);

        try {
            return $body();
        } catch (\Throwable $e) {
            $transaction->setStatus(SpanStatus::internalError());

            throw $e;
        } finally {
            $transaction->finish();
            // Restored, not nulled: a long-lived worker would otherwise attach
            // later work to this transaction.
            $scope->setSpan($previousSpan);
        }
    }

    /**
     * Notes a duration measured before the transaction opened, such as worker
     * boot. SentryMiddleware attaches it to the next sampled transaction.
     */
    public static function recordPreRequest(string $key, float $milliseconds): void
    {
        self::$preRequestMs[$key] = round($milliseconds, 3);
    }

    /**
     * Returns everything recorded since the last call and forgets it.
     *
     * @return array<string, float>
     */
    public static function drainPreRequest(): array
    {
        $drained = self::$preRequestMs;
        self::$preRequestMs = [];

        return $drained;
    }

    /**
     * Wraps a unit of in-request work in a span.
     *
     * @template T
     *
     * @param \Closure(): T $body
     *
     * @return T
     */
    public static function span(string $op, string $description, \Closure $body): mixed
    {
        return self::child($op, $description, static fn(?Span $span): mixed => $body());
    }

    /**
     * Wraps one outbound HTTP request in a span. $request receives the span,
     * or null when nothing is traced, so it can record the response status.
     *
     * @template T
     *
     * @param \Closure(?Span): T $request
     *
     * @return T
     */
    public static function http(string $method, string $url, \Closure $request): mixed
    {
        return self::child('http.client', $method . ' ' . self::scrubUrl($url), $request);
    }

    /**
     * Records a finished query as a span from $startedAt to now.
     *
     * @param string $query the parameterised template, never the bound values
     */
    public static function recordQuery(
        string $query,
        float $startedAt,
        ?int $rows,
        ?float $executeMs = null,
        bool $failed = false,
    ): void {
        $parent = self::sampledParent();

        if (!$parent instanceof Span) {
            return;
        }

        $span = $parent->startChild(
            SpanContext::make()
                ->setOp('db.sql.query')
                ->setDescription($query)
                ->setStartTimestamp($startedAt)
        );

        $data = [];
        if ($rows !== null) {
            $data['db.result.rows'] = $rows;
        }
        if ($executeMs !== null) {
            $data['db.execute_ms'] = round($executeMs, 3);
        }
        if ($data !== []) {
            $span->setData($data);
        }
        if ($failed) {
            $span->setStatus(SpanStatus::internalError());
        }

        $span->finish(microtime(true));
    }

    /** Scheme, host, port and path only: query strings and credentials never reach a span. */
    public static function scrubUrl(string $url): string
    {
        $parts = parse_url($url);

        if ($parts === false || !isset($parts['host'])) {
            return '(unparseable url)';
        }

        $scheme = isset($parts['scheme']) ? $parts['scheme'] . '://' : '';
        $port = isset($parts['port']) ? ':' . $parts['port'] : '';

        return $scheme . $parts['host'] . $port . ($parts['path'] ?? '');
    }

    /** The open span to attach children to, or null when nothing is being traced. */
    private static function sampledParent(): ?Span
    {
        $parent = SentrySdk::getIsolationScope()->getSpan();

        return $parent instanceof Span && $parent->getSampled() === true ? $parent : null;
    }

    /**
     * @template T
     *
     * @param \Closure(?Span): T $body
     *
     * @return T
     */
    private static function child(string $op, string $description, \Closure $body): mixed
    {
        $parent = self::sampledParent();

        if (!$parent instanceof Span) {
            return $body(null);
        }

        $scope = SentrySdk::getIsolationScope();
        $span = $parent->startChild(
            SpanContext::make()
                ->setOp($op)
                ->setDescription($description)
        );

        $scope->setSpan($span);

        try {
            return $body($span);
        } catch (\Throwable $e) {
            $span->setStatus(SpanStatus::internalError());

            throw $e;
        } finally {
            $span->finish();
            $scope->setSpan($parent);
        }
    }
}
