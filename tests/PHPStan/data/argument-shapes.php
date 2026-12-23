<?php

declare(strict_types=1);

namespace App;

use CrisperCode\Middleware\ErrorMiddleware;
use CrisperCode\Middleware\RequestResetMiddleware;
use Slim\App;
use Slim\Csrf\Guard;
use Tests\CrisperCode\PHPStan\Fixture\SessionGuard;
use Tests\CrisperCode\PHPStan\Fixture\WorkerReset;

const GUARD = 'Slim\Csrf\Guard';

function strings(App $app): void
{
    $app->add('CrisperCode\Middleware\RequestResetMiddleware');
    $app->add('\Slim\Csrf\Guard');
    $app->add('CrisperCode\Middleware\ErrorMiddleware');
}

function constant(App $app): void
{
    $app->add(RequestResetMiddleware::class);
    $app->add(GUARD);
    $app->add(ErrorMiddleware::class);
}

function instances(App $app, Guard $guard, RequestResetMiddleware $reset, ErrorMiddleware $errors): void
{
    $app->add($reset);
    $app->addMiddleware($guard);
    $app->addMiddleware($errors);
}

function subclasses(App $app): void
{
    $app->add(WorkerReset::class);
    $app->add(SessionGuard::class);
    $app->add(ErrorMiddleware::class);
}

function chained(App $app): void
{
    $app->add(RequestResetMiddleware::class)
        ->add(Guard::class)
        ->add(ErrorMiddleware::class);
}

function chainedCorrectly(App $app): void
{
    $app->add(Guard::class)->add(RequestResetMiddleware::class)->add(ErrorMiddleware::class);
}

function closureBetween(App $app): void
{
    $app->add(Guard::class);
    $app->add(static fn ($request, $handler) => $handler->handle($request));
    $app->add(RequestResetMiddleware::class);
    $app->add(ErrorMiddleware::class);
}

// The one after the guard does not stop the one before it from running after the guard.
function resetOnBothSides(App $app): void
{
    $app->add(RequestResetMiddleware::class);
    $app->add(Guard::class);
    $app->add(RequestResetMiddleware::class);
    $app->add(ErrorMiddleware::class);
}

// Not a call that adds anything: it only makes a closure of the method.
function firstClassCallable(App $app): void
{
    $app->add(RequestResetMiddleware::class);
    $app->add(Guard::class);
    $later = $app->add(...);
}

final class Wiring
{
    /**
     * @param App<null> $app
     */
    public function __construct(
        private readonly App $app,
        private readonly Guard $guard,
        private readonly RequestResetMiddleware $reset,
    ) {
    }

    public function properties(): void
    {
        $this->app->add($this->reset);
        $this->app->add($this->guard);
    }

    public function namedArgument(): void
    {
        $this->app->add(middleware: $this->reset);
        $this->app->add(middleware: Guard::class);
    }
}

function chainedThroughAddMiddleware(App $app, RequestResetMiddleware $reset): void
{
    $app->addMiddleware($reset)->add(Guard::class);
}
