<?php

declare(strict_types=1);

namespace App;

use CrisperCode\Middleware\ErrorMiddleware;
use CrisperCode\Middleware\RequestResetMiddleware;
use Slim\App;
use Slim\Csrf\Guard;

final class AppErrorMiddleware
{
}

final class Handler
{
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

// The error middleware may be added elsewhere, or be a class the rule cannot recognise.
function noErrorMiddleware(App $app): void
{
    $app->add(Guard::class);
    $app->add(RequestResetMiddleware::class);
    $app->add(Handler::class);
}

function errorMiddlewareOnBothSides(App $app): void
{
    $app->add(ErrorMiddleware::class);
    $app->add(Guard::class);
    $app->add(RequestResetMiddleware::class);
    $app->addErrorMiddleware(true, true, true);
}

function bothMistakes(App $app): void
{
    $app->add(ErrorMiddleware::class);
    $app->add(RequestResetMiddleware::class);
    $app->add(Guard::class);
}
