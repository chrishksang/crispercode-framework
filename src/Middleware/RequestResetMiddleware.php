<?php

declare(strict_types=1);

namespace CrisperCode\Middleware;

use CrisperCode\Service\AuthService;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Csrf\Guard;
use Slim\Views\Twig;

/**
 * Resets state that container singletons would otherwise carry from one
 * request into the next.
 *
 * Under a long-running worker (FrankenPHP worker mode) the container is built
 * once and serves many requests, each with its own session. Three services
 * hold on to the request they first saw:
 *
 * - `Slim\Csrf\Guard` binds its token storage to `$_SESSION['csrf']` by
 *   reference when it is constructed. `session_start()` replaces `$_SESSION`
 *   on the next request, so the guard keeps reading and writing the old array:
 *   every visitor served by the worker shares one set of tokens, and nothing
 *   is stored in their sessions. Calling `setStorage()` again binds the guard
 *   to the session of the current request.
 * - `AuthService` memoises the logged-in user.
 * - The Twig view keeps its globals. A value set during one request (`csrf`,
 *   an app's `is_admin`) is still there in the next unless that request
 *   overwrites it, and a request that fails early never does. Twig also
 *   refuses to add a global once it has rendered anything, so a global first
 *   set after the first render can never be set at all. Every request
 *   therefore starts by putting the globals back to their defaults, which on
 *   the first request also registers them before anything can render.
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
 * The `csrf` global is always reset (field names from the guard, no token).
 * An app that sets Twig globals of its own per request declares a default
 * for each in its container definitions, and from then on sets them with
 * `addGlobal()` as before:
 *
 *     RequestResetMiddleware::class => \DI\autowire()
 *         ->constructorParameter('globalDefaults', [
 *             'is_logged_in' => false,
 *             'is_admin' => false,
 *         ]),
 *
 * Choose defaults that are right for a page rendered before the app's own
 * code has run, such as an error page: logged out, not an admin. A global
 * the app adds per request without declaring it here keeps the problems
 * described above.
 *
 * The session must already be started when a request reaches this middleware.
 * If it is not, the guard throws a RuntimeException, which is deliberately
 * left to the error middleware: a request must not go on with a guard still
 * bound to somebody else's tokens. The globals are reset first, so the error
 * page is rendered with the defaults.
 *
 * It is for guards that keep their tokens in the session; one constructed
 * with its own storage would be switched to the session.
 *
 * Let the container autowire this class rather than constructing it by hand;
 * it may be given further services to reset. `AuthService` and `Twig` are
 * resolved from the container, so an app that binds either to a subclass has
 * that instance reset.
 */
class RequestResetMiddleware
{
    /**
     * @param array<string, mixed> $globalDefaults The app's own Twig globals and the value each
     *        starts every request with. `csrf` belongs to the framework and is not accepted.
     *
     * @throws InvalidArgumentException If a default is not keyed by a global's name, or is for `csrf`.
     */
    public function __construct(
        private readonly AuthService $authService,
        private readonly Guard $guard,
        private readonly Twig $twig,
        private readonly array $globalDefaults = [],
    ) {
        foreach (array_keys($globalDefaults) as $name) {
            if (!is_string($name) || $name === '') {
                throw new InvalidArgumentException(
                    'Global defaults must be keyed by the name of the Twig global, e.g. ["is_admin" => false].'
                );
            }
        }

        if (array_key_exists('csrf', $globalDefaults)) {
            throw new InvalidArgumentException(
                'The "csrf" Twig global is reset by the framework and cannot be given an app default.'
            );
        }
    }

    public function __invoke(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        // First: everything below can throw into the error middleware, whose page must not show the last request.
        $environment = $this->twig->getEnvironment();
        $environment->addGlobal('csrf', [
            'keys' => [
                'name' => $this->guard->getTokenNameKey(),
                'value' => $this->guard->getTokenValueKey(),
            ],
            'name' => null,
            'value' => null,
        ]);
        foreach ($this->globalDefaults as $name => $value) {
            $environment->addGlobal($name, $value);
        }

        $this->authService->resetState();

        // No argument: the guard rebinds to the live $_SESSION, creating its key if absent.
        $this->guard->setStorage();

        return $handler->handle($request);
    }
}
