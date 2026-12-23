<?php

declare(strict_types=1);

namespace CrisperCode\Middleware;

use CrisperCode\Service\AuthService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Csrf\Guard;

/**
 * Resets state that container singletons would otherwise carry from one
 * request into the next.
 *
 * Under a long-running worker (FrankenPHP worker mode) the container is built
 * once and serves many requests, each with its own session. Two services hold
 * on to the request they first saw:
 *
 * - `Slim\Csrf\Guard` binds its token storage to `$_SESSION['csrf']` by
 *   reference when it is constructed. `session_start()` replaces `$_SESSION`
 *   on the next request, so the guard keeps reading and writing the old array:
 *   every visitor served by the worker shares one set of tokens, and nothing
 *   is stored in their sessions. Calling `setStorage()` again binds the guard
 *   to the session of the current request.
 * - `AuthService` memoises the logged-in user.
 *
 * Register it so that it runs before the guard and inside the error
 * middleware. Slim runs the middleware added last first, so add it straight
 * after the guard:
 *
 *     $app->add(CsrfMiddleware::class);
 *     $app->add(Guard::class);
 *     $app->add(RequestResetMiddleware::class);  // runs before Guard
 *     $app->add(ErrorMiddleware::class);         // outermost
 *
 * Added before the guard instead, it runs after the guard has already checked
 * the request, so it has no effect, and nothing reports that. Keep a test in
 * the app that sends requests from more than one session through its real
 * middleware stack (`CrisperCode\Testing\MultiRequestHarness`).
 *
 * The session must already be started when a request reaches this middleware.
 * If it is not, the guard throws a RuntimeException, which is deliberately
 * left to the error middleware: a request must not go on with a guard still
 * bound to somebody else's tokens.
 *
 * It is for guards that keep their tokens in the session; one constructed
 * with its own storage would be switched to the session.
 *
 * Let the container autowire this class rather than constructing it by hand;
 * it may be given further services to reset. `AuthService` is resolved from
 * the container, so an app that binds it to a subclass has that instance
 * reset.
 */
class RequestResetMiddleware
{
    public function __construct(
        private readonly AuthService $authService,
        private readonly Guard $guard,
    ) {
    }

    public function __invoke(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $this->authService->resetState();

        // No argument: the guard rebinds to the live $_SESSION, creating its key if absent.
        $this->guard->setStorage();

        return $handler->handle($request);
    }
}
