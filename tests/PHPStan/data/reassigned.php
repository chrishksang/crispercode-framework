<?php

declare(strict_types=1);

namespace App;

use CrisperCode\Middleware\ErrorMiddleware;
use CrisperCode\Middleware\RequestResetMiddleware;
use Psr\Http\Message\ServerRequestInterface;
use Slim\App;
use Slim\Csrf\Guard;
use Slim\Factory\AppFactory;

function eachAppIsJudgedOnItsOwn(): void
{
    $app = AppFactory::create();
    $app->add(RequestResetMiddleware::class);
    $app->add(Guard::class);

    $app = AppFactory::create();
    $app->add(Guard::class);
    $app->add(RequestResetMiddleware::class);
}

function oneAppAfterAnother(ServerRequestInterface $request): void
{
    $app = AppFactory::create();
    $app->add(RequestResetMiddleware::class);
    $app->handle($request);

    $app = AppFactory::create();
    $app->add(Guard::class);
}

function errorMiddlewareOfTheAppBefore(): void
{
    $app = AppFactory::create();
    $app->addErrorMiddleware(true, true, true);

    $app = AppFactory::create();
    $app->add(Guard::class);
    $app->add(RequestResetMiddleware::class);
}

function resetOutsideTheErrorMiddlewareOfTheAppBefore(): void
{
    $app = AppFactory::create();
    $app->add(ErrorMiddleware::class);
    $app->add(Guard::class);
    $app->add(RequestResetMiddleware::class);

    $app = AppFactory::create();
    $app->add(Guard::class);
    $app->add(RequestResetMiddleware::class);
}

function guardOfTheAppBefore(): void
{
    $app = AppFactory::create();
    $app->add(Guard::class);

    $app = AppFactory::create();
    $app->add(ErrorMiddleware::class);
}

function assignedByReference(App $app, App $other): void
{
    $app->add(RequestResetMiddleware::class);
    $app = &$other;
    $app->add(Guard::class);
}

function assignedInAList(App $app): void
{
    $app->add(RequestResetMiddleware::class);
    [$app] = [AppFactory::create()];
    $app->add(Guard::class);
}

function assignedWhenNull(?App $app): void
{
    $app?->add(RequestResetMiddleware::class);
    $app ??= AppFactory::create();
    $app->add(Guard::class);
}

function assignedInALoop(App $app, App ...$others): void
{
    $app->add(RequestResetMiddleware::class);
    foreach ($others as $app) {
    }
    $app->add(Guard::class);
}

function assignedInAnArgument(App $app): void
{
    $app->add(RequestResetMiddleware::class);
    $app->add($app = AppFactory::create());
    $app->add(Guard::class);
}

final class Suite
{
    /** @var App<null> */
    private App $app;

    public function propertyAssigned(): void
    {
        $this->app = AppFactory::create();
        $this->app->add(RequestResetMiddleware::class);
        $this->app = AppFactory::create();
        $this->app->add(Guard::class);
    }
}
