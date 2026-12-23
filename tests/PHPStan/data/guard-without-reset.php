<?php

declare(strict_types=1);

namespace App;

use CrisperCode\Middleware\CsrfMiddleware;
use CrisperCode\Middleware\ErrorMiddleware;
use Slim\App;
use Slim\Csrf\Guard;

final class RequestStateMiddleware
{
}

function addMore(App $app): void
{
}

function stackFinishedHere(App $app): void
{
    $app->add(CsrfMiddleware::class);
    $app->add(Guard::class);
    $app->add(RequestStateMiddleware::class);
    $app->add(ErrorMiddleware::class);
}

function slimErrorMiddleware(App $app): void
{
    $app->add(Guard::class);
    $app->addErrorMiddleware(false, true, true);
}

// The rest of the stack is built somewhere else.
function noErrorMiddleware(App $app): void
{
    $app->add(CsrfMiddleware::class);
    $app->add(Guard::class);
}

function appHandedOnBeforeTheErrorMiddleware(App $app): void
{
    $app->add(Guard::class);
    addMore($app);
    $app->add(ErrorMiddleware::class);
}

function appCapturedBeforeTheErrorMiddleware(App $app): void
{
    $app->add(Guard::class);
    $later = static fn () => $app;
    $app->add(ErrorMiddleware::class);
}

function unrelatedStatementBetween(App $app): void
{
    $app->add(Guard::class);
    $debug = false;
    $app->add(ErrorMiddleware::class);
}

function appHandedOnAfterwards(App $app): void
{
    $app->add(Guard::class);
    $app->add(ErrorMiddleware::class);
    addMore($app);
}
