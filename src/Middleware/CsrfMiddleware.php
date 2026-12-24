<?php

declare(strict_types=1);

namespace CrisperCode\Middleware;

use LogicException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Csrf\Guard;
use Slim\Views\Twig;

/**
 * Sets the `csrf` Twig global from the token the CSRF guard put on the
 * request, for templates to print as hidden form fields.
 */
class CsrfMiddleware
{
    private const string GLOBAL_NOT_SET = 'The csrf Twig global could not be set, so forms would be rendered without'
        . ' their CSRF fields and be rejected. Twig rendered a template before the global was registered and cannot'
        . ' add one afterwards. Register CrisperCode\\Middleware\\RequestResetMiddleware, or create the view'
        . ' with TwigFactory and stop resetting Twig\'s globals between requests.';

    public function __construct(
        private Twig $twig,
        private Guard $guard,
    ) {
    }

    /**
     * @throws LogicException If Twig rendered a template while it had no `csrf` global.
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
        } catch (LogicException $e) {
            // Not caught and logged: the page would render with forms that cannot be submitted.
            throw new LogicException(self::GLOBAL_NOT_SET, 0, $e);
        }

        return $handler->handle($request);
    }
}
