<?php

declare(strict_types=1);

namespace CrisperCode\Middleware;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Slim\Csrf\Guard;
use Slim\Views\Twig;

/**
 * Middleware that injects CSRF token data into Twig templates as global variables.
 *
 * This makes CSRF token keys and values available to all templates for form protection,
 * allowing forms to include the necessary hidden fields for CSRF validation.
 *
 * Twig refuses to add a global once it has rendered anything, so `csrf` must
 * already exist by then: TwigFactory registers it when the view is created and
 * RequestResetMiddleware at the start of every request. The factory's
 * registration is lost in an app that empties Twig's globals itself before a
 * request; if the view then renders before this middleware first runs, the
 * global can no longer be set. That is reported as an error on every request
 * (to the logger, or to PHP's error log when none was injected) and the
 * request carries on, with forms rendered without their CSRF fields.
 */
class CsrfMiddleware
{
    private const string GLOBAL_NOT_SET = 'The csrf Twig global could not be set, so forms are rendered without their'
        . ' CSRF fields and will be rejected. Twig rendered a template before the global was registered and cannot'
        . ' add one afterwards. Register CrisperCode\\Middleware\\RequestResetMiddleware, or create the view'
        . ' with TwigFactory and stop resetting Twig\'s globals between requests.';

    public function __construct(
        private Twig $twig,
        private Guard $guard,
        private ?LoggerInterface $logger = null
    ) {
    }

    /**
     * Retrieves CSRF token keys and values from the request (set by the Slim CSRF Guard middleware)
     * and injects them into the Twig environment as global variables for use in templates.
     *
     * @param ServerRequestInterface $request The incoming HTTP request.
     * @param RequestHandlerInterface $handler The next request handler.
     * @return ResponseInterface The response from the next handler.
     */
    public function __invoke(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $nameKey = $this->guard->getTokenNameKey();
        $valueKey = $this->guard->getTokenValueKey();
        $name = $request->getAttribute($nameKey);
        $value = $request->getAttribute($valueKey);

        try {
            $this->twig->getEnvironment()->addGlobal('csrf', [
                'keys' => [
                    'name' => $nameKey,
                    'value' => $valueKey
                ],
                'name' => $name,
                'value' => $value
            ]);
        } catch (\LogicException $e) {
            // Reported, not rethrown: an app that has not yet adopted
            // RequestResetMiddleware would otherwise fail every request the
            // worker serves from here on, pages without a form included.
            if ($this->logger instanceof LoggerInterface) {
                $this->logger->error(self::GLOBAL_NOT_SET, ['exception' => $e]);
            } else {
                // PHP-DI autowiring leaves the optional logger out, and this must not go unreported.
                error_log(self::GLOBAL_NOT_SET . ' ' . $e->getMessage());
            }
        }

        return $handler->handle($request);
    }
}
