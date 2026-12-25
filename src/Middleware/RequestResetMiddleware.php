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
 * Resets what container singletons would otherwise carry from one request
 * into the next under a long-running worker: the CSRF guard's token storage
 * (bound by reference to the `$_SESSION` of the request that constructed the
 * guard), the user AuthService memoises, and Twig's globals.
 *
 * Twig refuses to add a global once it has rendered anything, so setting the
 * defaults on the first request is also what registers them.
 *
 * It is for guards that keep their tokens in the session; one constructed
 * with its own storage would be switched to the session.
 *
 * How an app registers it and declares its globals is in the README, under
 * "Running under a long-running worker".
 */
class RequestResetMiddleware
{
    /**
     * Meant to be autowired: further services to reset may be added to the signature.
     *
     * @param array<string, mixed> $globalDefaults The app's own Twig globals and the value each
     *        starts every request with.
     *
     * @throws InvalidArgumentException If a default is not keyed by a global's name, or is for `csrf` or
     *         `csp_nonce`.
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

        // This middleware runs inside ContentSecurityPolicyMiddleware and would replace the nonce it set.
        if (array_key_exists(ContentSecurityPolicyMiddleware::TWIG_GLOBAL, $globalDefaults)) {
            throw new InvalidArgumentException(
                'The "csp_nonce" Twig global is set and cleared by ContentSecurityPolicyMiddleware and cannot'
                . ' be given an app default.'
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

        // The guard puts its token on the request it hands on, so a request that already has one has passed it.
        if ($request->getAttribute($this->guard->getTokenNameKey()) !== null) {
            throw new LogicException(
                'RequestResetMiddleware ran after Slim\\Csrf\\Guard, which is too late to reset it. Slim runs the'
                . ' middleware added last first: call $app->add(RequestResetMiddleware::class) straight after'
                . ' $app->add(Guard::class).'
            );
        }

        $this->authService->resetState();

        // No argument: the guard rebinds to the live $_SESSION. It throws when no session is active, which
        // is not caught: the request must not go on with a guard bound to the previous session's tokens.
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
