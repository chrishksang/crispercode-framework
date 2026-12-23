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
 * Sets the `csrf` Twig global from the token the CSRF guard put on the
 * request, for templates to print as hidden form fields.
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
            // Twig takes no new global once it has rendered. That happens in an app that empties Twig's
            // globals itself and has not adopted RequestResetMiddleware. Reported, not rethrown: such an app
            // would otherwise fail every request the worker serves from here on.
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
