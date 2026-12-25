<?php

declare(strict_types=1);

namespace CrisperCode\Middleware;

use CrisperCode\Config\FrameworkConfig;
use CrisperCode\Utils\TraceArguments;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Slim\Exception\HttpMethodNotAllowedException;
use Slim\Exception\HttpNotFoundException;
use Slim\Views\Twig;

/**
 * Turns what the app throws into a response: a themed page for a browser, a
 * JSON body for a client that expects JSON.
 *
 * A route that does not exist is a 404 and a method the route does not take is
 * a 405 with an Allow header, in every environment. Anything else is a 500 in
 * production and is rethrown in development, so the full error can be seen.
 *
 * A request gets JSON when its path starts with one of the configured
 * prefixes, or when its Accept header names application/json and not
 * text/html. The JSON body is {"error": "<message>"} and never carries the
 * exception's own message.
 */
class ErrorMiddleware implements MiddlewareInterface
{
    /** Set on the request for what runs inside this middleware. */
    public const string REQUEST_ATTRIBUTE = 'crispercode.inside_error_middleware';

    private bool $displayErrorDetails;
    private string $appName;

    /**
     * @param list<string> $jsonPathPrefixes Paths whose errors are answered in JSON, e.g. ['/api/']. A
     *        prefix is compared as written, so end it with a slash unless '/apiary' should match too.
     */
    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private Twig $view,
        private LoggerInterface $logger,
        FrameworkConfig $config,
        private array $jsonPathPrefixes = [],
    ) {
        TraceArguments::hideWhereDeployed($config->getEnvironment());
        $this->displayErrorDetails = $config->isDevelopment();
        $this->appName = $config->getAppName();
    }

    /**
     * Process the request and catch any unhandled exceptions.
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        try {
            return $handler->handle($request->withAttribute(self::REQUEST_ATTRIBUTE, true));
        } catch (\Throwable $e) {
            return $this->handleException($request, $e);
        }
    }

    /**
     * Handle the caught exception.
     */
    private function handleException(ServerRequestInterface $request, \Throwable $exception): ResponseInterface
    {
        $this->log($request, $exception);

        $wantsJson = $this->wantsJson($request);

        if ($exception instanceof HttpNotFoundException) {
            $response = $this->responseFactory->createResponse(404);
            if ($wantsJson) {
                return $this->json($response, 'Not found');
            }

            return $this->view->render($response, '404.twig', [
                'title' => 'Page Not Found',
                'error_code' => 404
            ]);
        }

        // The client's mistake, like a 404: answered the same way in every environment.
        if ($exception instanceof HttpMethodNotAllowedException) {
            $response = $this->responseFactory->createResponse(405)
                ->withHeader('Allow', implode(', ', $exception->getAllowedMethods()));
            if ($wantsJson) {
                return $this->json($response, 'Method not allowed');
            }

            return $this->renderErrorPage($request, $response, 'Method Not Allowed', 405);
        }

        // In development mode, re-throw to show detailed error
        if ($this->displayErrorDetails) {
            throw $exception;
        }

        $response = $this->responseFactory->createResponse(500);
        if ($wantsJson) {
            return $this->json($response, 'Internal server error');
        }

        // In production, show themed error page
        return $this->renderErrorPage($request, $response, 'Oops! Something went wrong', 500);
    }

    /**
     * Only the path of the URL is logged: a query string carries tokens and search terms.
     */
    private function log(ServerRequestInterface $request, \Throwable $exception): void
    {
        $thrownAt = [
            'file' => $exception->getFile(),
            'line' => $exception->getLine(),
        ];
        $where = [
            'path' => $request->getUri()->getPath(),
            'method' => $request->getMethod(),
        ];

        // A 404 or 405 is routine. Its message and trace are left out because they may quote the
        // request; file and line are enough to find a controller that threw it.
        match (true) {
            $exception instanceof HttpNotFoundException
                => $this->logger->notice('Not found', ['status' => 404, ...$thrownAt, ...$where]),
            $exception instanceof HttpMethodNotAllowedException
                => $this->logger->notice('Method not allowed', ['status' => 405, ...$thrownAt, ...$where]),
            default => $this->logger->error('Unhandled exception', [
                'message' => $exception->getMessage(),
                ...$thrownAt,
                'trace' => $exception->getTraceAsString(),
                ...$where,
            ]),
        };
    }

    /**
     * Whether the client expects JSON back and not a page.
     */
    private function wantsJson(ServerRequestInterface $request): bool
    {
        $path = $request->getUri()->getPath();
        foreach ($this->jsonPathPrefixes as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return true;
            }
        }

        // A browser's Accept lists text/html first and may add JSON further down; fetch() and
        // API clients that want JSON name it without text/html.
        $accept = strtolower($request->getHeaderLine('Accept'));

        return str_contains($accept, 'application/json') && !str_contains($accept, 'text/html');
    }

    /**
     * The message is fixed text: the exception's own may hold what a client should not see.
     */
    private function json(ResponseInterface $response, string $message): ResponseInterface
    {
        $response->getBody()->write((string) json_encode(['error' => $message]));

        return $response->withHeader('Content-Type', 'application/json');
    }

    private function renderErrorPage(
        ServerRequestInterface $request,
        ResponseInterface $response,
        string $title,
        int $status
    ): ResponseInterface {
        try {
            return $this->view->render($response, 'error.twig', [
                'title' => $title,
                'error_code' => $status,
            ]);
        } catch (\Throwable) {
            // If template rendering fails, return a basic HTML response
            $nonce = $request->getAttribute(ContentSecurityPolicyMiddleware::REQUEST_ATTRIBUTE);
            $response->getBody()->write($this->getFallbackHtml(is_string($nonce) ? $nonce : ''));
            return $response;
        }
    }

    /**
     * Get fallback HTML if template rendering fails.
     */
    private function getFallbackHtml(string $nonce): string
    {
        $appName = htmlspecialchars($this->appName, ENT_QUOTES, 'UTF-8');
        // A policy with a nonce in style-src blocks a bare <style>.
        $styleNonce = $nonce === '' ? '' : ' nonce="' . htmlspecialchars($nonce, ENT_QUOTES, 'UTF-8') . '"';

        return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Error - {$appName}</title>
    <style{$styleNonce}>
        body {
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
            background: #0f0f1a;
            color: #e2e8f0;
            display: flex;
            align-items: center;
            justify-content: center;
            min-height: 100vh;
            margin: 0;
            text-align: center;
        }
        h1 { color: #ffffff; margin-bottom: 1rem; }
        p { color: #94a3b8; }
        a { color: #6366f1; text-decoration: none; }
        a:hover { text-decoration: underline; }
    </style>
</head>
<body>
    <div>
        <h1>Oops! Something went wrong</h1>
        <p>We're sorry, but something unexpected happened.</p>
        <p><a href="/">Go back home</a></p>
    </div>
</body>
</html>
HTML;
    }
}
