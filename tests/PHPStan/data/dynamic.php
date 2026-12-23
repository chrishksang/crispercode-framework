<?php

declare(strict_types=1);

namespace App;

use CrisperCode\Middleware\ErrorMiddleware;
use CrisperCode\Middleware\RequestResetMiddleware;
use Psr\Container\ContainerInterface;
use Psr\Http\Server\MiddlewareInterface;
use Slim\App;
use Slim\Csrf\Guard;
use Slim\Factory\AppFactory;
use Tests\CrisperCode\PHPStan\Fixture\AppBuilder;
use Tests\CrisperCode\PHPStan\Fixture\Kernel;

function variableArgument(App $app, string $middleware): void
{
    $app->add(RequestResetMiddleware::class);
    $app->add(Guard::class);
    $app->add($middleware);
    $app->add(ErrorMiddleware::class);
}

function serviceId(App $app): void
{
    $app->add(RequestResetMiddleware::class);
    $app->add(Guard::class);
    $app->add('errors');
}

function fromTheContainer(App $app, ContainerInterface $container): void
{
    $app->add($container->get(Guard::class));
    $app->add(ErrorMiddleware::class);
}

function anyMiddleware(App $app, MiddlewareInterface $middleware): void
{
    $app->add(Guard::class);
    $app->addMiddleware($middleware);
    $app->add(ErrorMiddleware::class);
}

function arrayCallable(App $app, Kernel $kernel): void
{
    $app->add(Guard::class);
    $app->add([$kernel, 'process']);
    $app->add(ErrorMiddleware::class);
}

function conditional(App $app, bool $worker): void
{
    $app->add(Guard::class);
    if ($worker) {
        $app->add(RequestResetMiddleware::class);
    }
    $app->add(ErrorMiddleware::class);
}

function conditionalGuard(App $app, bool $csrf): void
{
    $app->add(RequestResetMiddleware::class);
    if ($csrf) {
        $app->add(Guard::class);
    }
    $app->add(ErrorMiddleware::class);
}

function loop(App $app): void
{
    foreach ([RequestResetMiddleware::class, Guard::class, ErrorMiddleware::class] as $middleware) {
        $app->add($middleware);
    }
}

function loopOfConstants(App $app): void
{
    $app->add(RequestResetMiddleware::class);
    for ($i = 0; $i < 1; $i++) {
        $app->add(Guard::class);
    }
    $app->add(ErrorMiddleware::class);
}

function ternary(App $app, bool $worker): void
{
    $app->add(RequestResetMiddleware::class);
    $worker ? $app->add(Guard::class) : null;
    $app->add(ErrorMiddleware::class);
}

function resultUsed(App $app): void
{
    $app->add(RequestResetMiddleware::class);
    $same = $app->add(Guard::class);
    $same->add(ErrorMiddleware::class);
}

function receiverIsACall(): void
{
    $app = AppFactory::create();
    $app->add(Guard::class);
    AppFactory::create()->add(RequestResetMiddleware::class);
    $app->add(ErrorMiddleware::class);
}

function receiverIsACallInACondition(bool $worker): void
{
    $app = AppFactory::create();
    $app->add(Guard::class);
    if ($worker) {
        AppFactory::create()->add(RequestResetMiddleware::class);
    }
    $app->add(ErrorMiddleware::class);
}

function addedAgainInACondition(App $app, bool $worker): void
{
    $app->add(RequestResetMiddleware::class);
    $app->add(Guard::class);
    if ($worker) {
        $app->add(RequestResetMiddleware::class);
    }
    $app->add(ErrorMiddleware::class);
}

function addedInAClosure(App $app): void
{
    $app->add(Guard::class);
    $addReset = static function () use ($app): void {
        $app->add(RequestResetMiddleware::class);
    };
    $addReset();
    $app->add(ErrorMiddleware::class);
}

function guardHere(App $app): void
{
    $app->add(Guard::class);
}

function resetThere(App $app): void
{
    $app->add(RequestResetMiddleware::class);
    $app->add(ErrorMiddleware::class);
}

function noArgument(App $app): void
{
    $app->add(RequestResetMiddleware::class);
    $app->add(Guard::class);
    $app->add();
}

// Unpacking an object gives what it iterates over, not the object.
function unpackedArgument(App $app, \ArrayIterator $more): void
{
    $app->add(Guard::class);
    $app->add(...$more);
    $app->add(ErrorMiddleware::class);
}

/**
 * @param 'Slim\Csrf\Guard'|'CrisperCode\Middleware\ErrorMiddleware' $either
 */
function oneOfTwoStrings(App $app, string $either): void
{
    $app->add(RequestResetMiddleware::class);
    $app->add($either);
}

/**
 * @param 'Slim\Csrf\Guard'|null $guard
 */
function stringOrNull(App $app, ?string $guard): void
{
    $app->add(RequestResetMiddleware::class);
    $app->add($guard);
}

function oneOfTwoObjects(App $app, Guard|RequestResetMiddleware $either): void
{
    $app->add(RequestResetMiddleware::class);
    $app->add($either);
    $app->add(ErrorMiddleware::class);
}

function oneOfTwoObjectsAfterTheGuard(App $app, Guard|RequestResetMiddleware $either): void
{
    $app->add(Guard::class);
    $app->add($either);
    $app->add(ErrorMiddleware::class);
}

function objectOrNull(App $app, ?Guard $guard): void
{
    $app->add(RequestResetMiddleware::class);
    $app->add($guard);
}

function addedInAnArrowFunction(App $app): void
{
    $app->add(RequestResetMiddleware::class);
    $app->add(Guard::class);
    $more = static fn () => $app->add(RequestResetMiddleware::class);
}

// The app of another object may be any of the apps in the list.
function propertyOfAnotherObject(Kernel $kernel): void
{
    $kernel->app->add(RequestResetMiddleware::class);
    $kernel->app->add(Guard::class);
}

function propertyOfAnotherObjectInTheSameList(App $app, Kernel $kernel): void
{
    $app->add(RequestResetMiddleware::class);
    $app->add(Guard::class);
    $kernel->app->add(ErrorMiddleware::class);
}

// Each call makes another app.
function chainThatDoesNotStartFromAnApp(AppBuilder $builder): void
{
    $builder->add()->add(RequestResetMiddleware::class);
    $builder->add()->add(Guard::class);
}
