<?php

declare(strict_types=1);

namespace App;

use CrisperCode\Middleware\ErrorMiddleware;
use CrisperCode\Middleware\RequestLoggingMiddleware;
use CrisperCode\Middleware\RequestResetMiddleware;
use Slim\App;
use Slim\Csrf\Guard;
use Slim\Factory\AppFactory;
use Tests\CrisperCode\PHPStan\Fixture\AppErrorMiddleware;

function addMore(App $app): void
{
}

function outermost(App $app): App
{
    return $app;
}

function frameworkErrorMiddlewareFirst(App $app): void
{
    $app->add(ErrorMiddleware::class);
    $app->add(Guard::class);
    $app->add(RequestResetMiddleware::class);
}

function slimErrorMiddlewareFirst(App $app): void
{
    $app->addErrorMiddleware(true, true, true);
    $app->add(Guard::class);
    $app->add(RequestResetMiddleware::class);
    $app->add(RequestLoggingMiddleware::class);
}

function bothMistakes(App $app): void
{
    $app->add(ErrorMiddleware::class);
    $app->add(RequestResetMiddleware::class);
    $app->add(Guard::class);
    // Routes are added elsewhere.
}

function appReturned(): App
{
    $app = AppFactory::create();
    $app->add(ErrorMiddleware::class);
    $app->add(Guard::class);
    $app->add(RequestResetMiddleware::class);

    return $app;
}

function nothingReturned(App $app): void
{
    $app->add(ErrorMiddleware::class);
    $app->add(Guard::class);
    $app->add(RequestResetMiddleware::class);

    return;
}

function slimErrorMiddlewareLast(App $app): void
{
    $app->add(Guard::class);
    $app->add(RequestResetMiddleware::class);
    $app->addRoutingMiddleware();
    $app->addErrorMiddleware(true, true, true);
}

function ownErrorMiddlewareLast(App $app): void
{
    $app->add(Guard::class);
    $app->add(RequestResetMiddleware::class);
    $app->add(AppErrorMiddleware::class);
}

// Recognised by name only, so not enough to say the reset is outside it.
function ownErrorMiddlewareFirst(App $app): void
{
    $app->add(AppErrorMiddleware::class);
    $app->add(Guard::class);
    $app->add(RequestResetMiddleware::class);
}

// What is named like an error middleware and added after the reset may be the one that matters.
function ownErrorMiddlewareOutsideSlims(App $app): void
{
    $app->addErrorMiddleware(true, true, true);
    $app->add(Guard::class);
    $app->add(RequestResetMiddleware::class);
    $app->add(AppErrorMiddleware::class);
}

// The error middleware may be added elsewhere, or be a class the rule cannot recognise.
function noErrorMiddleware(App $app): void
{
    $app->add(Guard::class);
    $app->add(RequestResetMiddleware::class);
    $app->add(RequestLoggingMiddleware::class);
}

function errorMiddlewareOnBothSides(App $app): void
{
    $app->add(ErrorMiddleware::class);
    $app->add(Guard::class);
    $app->add(RequestResetMiddleware::class);
    $app->addErrorMiddleware(true, true, true);
}

// Whatever is given the app after the reset may add the error middleware that goes around it.
function appHandedOnAfterwards(App $app): void
{
    $app->addErrorMiddleware(true, true, true);
    $app->add(Guard::class);
    $app->add(RequestResetMiddleware::class);
    addMore($app);
}

function appRunAfterwards(App $app): void
{
    $app->addErrorMiddleware(true, true, true);
    $app->add(Guard::class);
    $app->add(RequestResetMiddleware::class);
    $app->run();
}

function includeAfterwards(App $app): void
{
    $app->addErrorMiddleware(true, true, true);
    $app->add(Guard::class);
    $app->add(RequestResetMiddleware::class);
    require __DIR__ . '/more-middleware.php';
}

function somethingElseReturned(App $app): object
{
    $app->addErrorMiddleware(true, true, true);
    $app->add(Guard::class);
    $app->add(RequestResetMiddleware::class);

    return outermost($app);
}
