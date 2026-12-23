<?php

declare(strict_types=1);

namespace CrisperCode\Middleware;

use CrisperCode\Service\AuthService;
use InvalidArgumentException;
use LogicException;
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
 * Added before the guard instead, it runs too late to reset it, and throws a
 * LogicException on the first request the guard lets through.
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
 * Nothing may render a template before this middleware has run once: not
 * while the app boots, and not a middleware added outside it whose failure
 * reaches the error page on the first request. Twig would then refuse the
 * declared globals, and every request fails here with a LogicException that
 * names the global. An app rules that out by also registering its globals
 * where the view is built, straight after `TwigFactory::create()`:
 *
 *     $twig->getEnvironment()->addGlobal('is_admin', false);
 *
 * `csrf` needs no such step when the view comes from TwigFactory.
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

    /**
     * @throws LogicException If Twig rendered a template before a global was registered, or the guard ran first.
     * @throws \RuntimeException If no session is active for the guard to bind to.
     */
    public function __invoke(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        // First: everything below can throw into the error middleware, whose page must not show the last request.
        $this->setGlobal('csrf', [
            'keys' => [
                'name' => $this->guard->getTokenNameKey(),
                'value' => $this->guard->getTokenValueKey(),
            ],
            'name' => null,
            'value' => null,
        ]);
        foreach ($this->globalDefaults as $name => $value) {
            $this->setGlobal($name, $value);
        }

        // The guard puts its token on the request it hands on, so a request that already has one has
        // passed the guard: resetting it now would be too late, and would go unnoticed.
        if ($request->getAttribute($this->guard->getTokenNameKey()) !== null) {
            throw new LogicException(
                'RequestResetMiddleware ran after Slim\\Csrf\\Guard, which is too late to reset it. Slim runs the'
                . ' middleware added last first: call $app->add(RequestResetMiddleware::class) straight after'
                . ' $app->add(Guard::class).'
            );
        }

        $this->authService->resetState();

        // No argument: the guard rebinds to the live $_SESSION, creating its key if absent.
        $this->guard->setStorage();

        return $handler->handle($request);
    }

    private function setGlobal(string $name, mixed $value): void
    {
        try {
            $this->twig->getEnvironment()->addGlobal($name, $value);
        } catch (LogicException $e) {
            // Twig's own message names neither the cause nor the way out.
            throw new LogicException(sprintf(
                'The Twig global "%s" could not be given its default: a template was rendered before'
                . ' RequestResetMiddleware first ran, and Twig cannot add a global after that. Render nothing'
                . ' before the first request reaches this middleware, or also register the global where the'
                . ' view is built, with $twig->getEnvironment()->addGlobal().',
                $name
            ), 0, $e);
        }
    }
}
