<?php

declare(strict_types=1);

namespace App;

use CrisperCode\Middleware\ErrorMiddleware;
use CrisperCode\Middleware\RequestLoggingMiddleware;
use CrisperCode\Middleware\RequestResetMiddleware;
use Slim\App;
use Slim\Csrf\Guard;
use Slim\Factory\AppFactory;

// Whoever calls any of these can still add the error middleware that goes around the reset, and what
// follows the calls in a front controller cannot be followed, so a reset added after one is never reported.

function wire(App $app): void
{
    $app->add(ErrorMiddleware::class);
    $app->add(Guard::class);
    $app->add(RequestResetMiddleware::class);
}

function build(): App
{
    $app = AppFactory::create();
    $app->addErrorMiddleware(true, true, true);
    $app->add(Guard::class);
    $app->add(RequestResetMiddleware::class);

    return $app;
}

function moreAddedAfterTheReset(App $app): void
{
    $app->addErrorMiddleware(true, true, true);
    $app->add(Guard::class);
    $app->add(RequestResetMiddleware::class);
    $app->add(RequestLoggingMiddleware::class);
}

function appRunAfterwards(App $app): void
{
    $app->add(ErrorMiddleware::class);
    $app->add(Guard::class);
    $app->add(RequestResetMiddleware::class);
    $app->run();
}

class Wiring
{
    /** @var App<null> */
    private App $app;

    public function __construct()
    {
        $this->app = AppFactory::create();
    }

    public function wire(): void
    {
        $this->app->add(ErrorMiddleware::class);
        $this->app->add(Guard::class);
        $this->app->add(RequestResetMiddleware::class);
    }
}

// The error middleware first does not stop the reset before the guard from being reported.
function resetBeforeTheGuardToo(App $app): void
{
    $app->add(ErrorMiddleware::class);
    $app->add(RequestResetMiddleware::class);
    $app->add(Guard::class);
}
