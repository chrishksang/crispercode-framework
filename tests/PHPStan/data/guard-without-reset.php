<?php

declare(strict_types=1);

namespace App;

use CrisperCode\Middleware\CsrfMiddleware;
use CrisperCode\Middleware\ErrorMiddleware;
use CrisperCode\Middleware\RequestResetMiddleware;
use CrisperCode\Service\AuthService;
use Slim\App;
use Slim\Csrf\Guard;
use Slim\Views\Twig;
use Slim\Views\TwigMiddleware;
use Tests\CrisperCode\PHPStan\Fixture\AppErrorMiddleware;
use Tests\CrisperCode\PHPStan\Fixture\ErrorPages;
use Tests\CrisperCode\PHPStan\Fixture\Kernel;
use Tests\CrisperCode\PHPStan\Fixture\RequestStateMiddleware;

function addMore(App $app): void
{
}

function debug(App $app): bool
{
    return false;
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
    $app->addBodyParsingMiddleware();
    $app->addRoutingMiddleware();
    $app->addErrorMiddleware(false, true, true);
}

function errorMiddlewareSubclass(App $app): void
{
    $app->add(Guard::class);
    $app->add(ErrorPages::class);
}

function slimErrorMiddlewareByItsClass(App $app): void
{
    $app->add(Guard::class);
    $app->add(\Slim\Middleware\ErrorMiddleware::class);
}

// What is added after the error middleware is outside it, so a reset added there is no better than none.
function appHandedOnAfterwards(App $app): void
{
    $app->add(Guard::class);
    $app->add(ErrorMiddleware::class);
    addMore($app);
}

// The rest of the stack is built somewhere else.
function noErrorMiddleware(App $app): void
{
    $app->add(CsrfMiddleware::class);
    $app->add(Guard::class);
}

// An error middleware by its name alone does not say the stack is finished.
function errorMiddlewareByNameOnly(App $app): void
{
    $app->add(Guard::class);
    $app->add(AppErrorMiddleware::class);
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

// Added in the wrong place, which is for whoever can see that it is the same app to say.
function resetAddedBeforeSomethingElse(App $app): void
{
    $app->add(RequestResetMiddleware::class);
    $debug = false;
    $app->add(Guard::class);
    $app->add(ErrorMiddleware::class);
}

function resetBuiltInPlaceBeforeTheGuard(App $app, AuthService $auth, Guard $guard, Twig $twig): void
{
    $app->add(new RequestResetMiddleware($auth, $guard, $twig));
    $app->add(Guard::class);
    $app->add(ErrorMiddleware::class);
}

function keptByAnObjectBuiltEarlier(App $app): void
{
    $kernel = new Kernel($app);
    $app->add(Guard::class);
    $kernel->addWorkerMiddleware();
    $app->add(ErrorMiddleware::class);
}

function capturedByAClosureDefinedEarlier(App $app): void
{
    $addReset = static function () use ($app): void {
        $app->add(RequestResetMiddleware::class);
    };
    $app->add(Guard::class);
    $addReset();
    $app->add(ErrorMiddleware::class);
}

function addedThroughAnAlias(App $app): void
{
    $slim = $app;
    $app->add(Guard::class);
    $slim->add(RequestResetMiddleware::class);
    $app->add(ErrorMiddleware::class);
}

function includeBetween(App $app): void
{
    $app->add(Guard::class);
    require __DIR__ . '/worker-middleware.php';
    $app->add(ErrorMiddleware::class);
}

function compactBetween(App $app): void
{
    $app->add(Guard::class);
    addMore(...compact('app'));
    $app->add(ErrorMiddleware::class);
}

function variableVariableBetween(App $app, string $name): void
{
    $app->add(Guard::class);
    addMore($$name);
    $app->add(ErrorMiddleware::class);
}

function handedOnInAnArgument(App $app, Twig $twig): void
{
    $app->add(Guard::class);
    $app->add(TwigMiddleware::create($app, $twig));
    $app->add(ErrorMiddleware::class);
}

function handedToAConstructor(App $app): void
{
    $app->add(Guard::class);
    $app->add(new Kernel($app));
    $app->add(ErrorMiddleware::class);
}

// A middleware written in place may be what resets the guard.
function closureAdded(App $app): void
{
    $app->add(Guard::class);
    $app->add(static function ($request, $handler) {
        return $handler->handle($request);
    });
    $app->add(ErrorMiddleware::class);
}

function arrowFunctionAdded(App $app): void
{
    $app->add(Guard::class);
    $app->add(static fn ($request, $handler) => $handler->handle($request));
    $app->add(ErrorMiddleware::class);
}

function anonymousClassAdded(App $app): void
{
    $app->add(Guard::class);
    $app->add(new class {
        public function __invoke($request, $handler)
        {
            return $handler->handle($request);
        }
    });
    $app->add(ErrorMiddleware::class);
}

function anonymousClassInAVariableAdded(App $app): void
{
    $reset = new class {
    };
    $app->add(Guard::class);
    $app->add($reset);
    $app->add(ErrorMiddleware::class);
}

function closureInAVariableAdded(App $app, \Closure $reset): void
{
    $app->add(Guard::class);
    $app->add($reset);
    $app->add(ErrorMiddleware::class);
}

// Slim asks the container for it, and what a name that is no class stands for there cannot be known.
function classThatDoesNotExistAdded(App $app): void
{
    $app->add(Guard::class);
    $app->add(WorkerState::class);
    $app->add(ErrorMiddleware::class);
}

// An argument that runs code may hand the app on or add to it, whatever the call it is given to adds.
function functionCallInAnArgument(App $app): void
{
    $app->add(Guard::class);
    $app->addErrorMiddleware(debug($app), true, true);
}

function newInAnArgument(App $app): void
{
    $app->add(Guard::class);
    $app->add(new ErrorPages($app));
}

function castInAnArgument(App $app, object $debug): void
{
    $app->add(Guard::class);
    $app->addErrorMiddleware((bool) $debug, true, true);
}

/**
 * @param \ArrayAccess<string, bool> $settings
 */
function arrayFetchInAnArgument(App $app, \ArrayAccess $settings): void
{
    $app->add(Guard::class);
    $app->addErrorMiddleware($settings['debug'], true, true);
}

/**
 * @param array<string, mixed> $settings
 */
function castOfAnArrayFetchInAnArgument(App $app, array $settings): void
{
    $app->add(Guard::class);
    $app->addErrorMiddleware((bool) $settings['debug'], true, true);
}

function methodCallInAnArgument(App $app, \Psr\Container\ContainerInterface $settings): void
{
    $app->add(Guard::class);
    $app->addErrorMiddleware($settings->get('debug'), true, true);
}

function closureInAnArgument(App $app): void
{
    $app->add(Guard::class);
    $app->addErrorMiddleware(true, true, true, static function () use ($app): void {
        addMore($app);
    });
}

function arrowFunctionInAnArgument(App $app): void
{
    $app->add(Guard::class);
    $app->addErrorMiddleware(true, true, true, static fn () => $app);
}

function ternaryInAnArgument(App $app, bool $debug): void
{
    $app->add(Guard::class);
    $app->addErrorMiddleware($debug ? true : false, true, true);
}

function comparisonInAnArgument(App $app, string $environment): void
{
    $app->add(Guard::class);
    $app->addErrorMiddleware($environment === 'dev', true, true);
}

function assignmentInAnArgument(App $app): void
{
    $app->add(Guard::class);
    $app->addErrorMiddleware($debug = true, true, true);
}

// The error middleware added before the guard is inside it, and says nothing about what is added after.
function errorMiddlewareBeforeTheGuardOnly(App $app): void
{
    $app->add(ErrorMiddleware::class);
    $app->add(Guard::class);
    $app->add(CsrfMiddleware::class);
}

// add(...) makes a closure and adds nothing.
function firstClassCallable(App $app): void
{
    $app->add(Guard::class);
    $app->add(...);
    $app->add(ErrorMiddleware::class);
}
