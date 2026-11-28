<?php

declare(strict_types=1);

namespace CrisperCode\Sentry;

use MeekroDB;

/** One span per query on a MeekroDB connection. */
final class QueryTracing
{
    /**
     * Brackets each query from pre_run to post_run, so the span covers the
     * fetch loop as well as execute.
     *
     * One slot rather than a stack: a driver error mid-fetch skips post_run,
     * and a stack would keep that orphaned start time for the life of the
     * worker. queryWalk() and queryRaw() skip the fetch loop, so their spans
     * end at execute.
     */
    public static function install(MeekroDB $db): void
    {
        $startedAt = null;

        $db->addHook('pre_run', static function (array $args) use (&$startedAt): void {
            $startedAt = microtime(true);
        });

        // $args['query'] is the parameterised template; the params are not passed on.
        $db->addHook('post_run', static function (array $args) use (&$startedAt): void {
            $queryStartedAt = $startedAt ?? microtime(true);
            $startedAt = null;

            Tracing::recordQuery(
                is_string($args['query'] ?? null) ? $args['query'] : '(unknown query)',
                $queryStartedAt,
                is_int($args['rows'] ?? null) ? $args['rows'] : null,
                is_numeric($args['runtime'] ?? null) ? (float) $args['runtime'] : null,
                ($args['exception'] ?? null) instanceof \Throwable
            );
        });
    }
}
