<?php

declare(strict_types=1);

namespace CrisperCode\Sentry;

use Psr\Http\Message\ResponseInterface;
use Slim\Views\Twig;

/**
 * A Twig view that records each render as a span.
 *
 * Adopts the wrapped view's environment, so wrap last: extensions and globals
 * added to the inner view afterwards are not seen here.
 */
final class TracedTwig extends Twig
{
    public function __construct(Twig $inner)
    {
        parent::__construct($inner->getLoader());

        $this->environment = $inner->getEnvironment();

        foreach ($inner->getIterator() as $key => $value) {
            $this->offsetSet($key, $value);
        }
    }

    public function render(ResponseInterface $response, string $template, array $data = []): ResponseInterface
    {
        return Tracing::span(
            'view.render',
            $template,
            fn(): ResponseInterface => parent::render($response, $template, $data)
        );
    }
}
