<?php

declare(strict_types=1);

namespace App;

use CrisperCode\Middleware\ErrorMiddleware;
use CrisperCode\Middleware\RequestResetMiddleware;
use Slim\App;
use Slim\Csrf\Guard;
use Slim\Interfaces\RouteGroupInterface;

final class Stack
{
    public function add(string $middleware): self
    {
        return $this;
    }
}

function ownStack(Stack $app): void
{
    $app->add(RequestResetMiddleware::class);
    $app->add(Guard::class);
    $app->add(ErrorMiddleware::class);
}

function routeGroup(RouteGroupInterface $app): void
{
    $app->add(RequestResetMiddleware::class);
    $app->add(Guard::class);
    $app->add(ErrorMiddleware::class);
}

function untyped($app): void
{
    $app->add(RequestResetMiddleware::class);
    $app->add(Guard::class);
    $app->add(ErrorMiddleware::class);
}

function maybeAnApp(App|Stack $app): void
{
    $app->add(RequestResetMiddleware::class);
    $app->add(Guard::class);
    $app->add(ErrorMiddleware::class);
}

function groupOnAnApp(App $app): void
{
    $app->group('/admin', static function (): void {
    })->add(Guard::class);
    $app->add(ErrorMiddleware::class);
}

// The second call is not on the app, so the statement is not one that only adds to it.
function chainThatLeavesTheApp(App $app): void
{
    $app->add(Guard::class);
    $app->addRoutingMiddleware()->add(RequestResetMiddleware::class);
    $app->add(ErrorMiddleware::class);
}
