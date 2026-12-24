<?php

declare(strict_types=1);

namespace CrisperCode\Middleware;

use CrisperCode\Security\ContentSecurityPolicy;
use InvalidArgumentException;
use LogicException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Views\Twig;

/**
 * Sends a Content-Security-Policy with a nonce made for the request, and gives
 * that nonce to templates as the `csp_nonce` Twig global and to controllers as
 * the `csp_nonce` request attribute.
 *
 * It has to be the outermost middleware, added after the error middleware, so
 * that the pages the error middleware renders carry the header and a nonce
 * that matches it. The Twig global holds the nonce only while the request is
 * inside this middleware and is put back to what it was, an empty string,
 * when the request leaves: a page rendered outside it, or under a long-running
 * worker before the next request reaches it, has no nonce. Twig's
 * resetGlobals() undoes that and must not be called by the app.
 *
 * A response that already has the header this middleware would send keeps its
 * own, and a 304 gets none. How an app registers it and changes the policy is
 * in the README, under
 * "Content Security Policy".
 */
class ContentSecurityPolicyMiddleware implements MiddlewareInterface
{
    public const string TWIG_GLOBAL = 'csp_nonce';
    public const string REQUEST_ATTRIBUTE = 'csp_nonce';
    public const string HEADER = 'Content-Security-Policy';
    public const string REPORT_ONLY_HEADER = 'Content-Security-Policy-Report-Only';

    private const array SCRIPT_DIRECTIVES = ['script-src', 'script-src-elem'];
    private const array STYLE_DIRECTIVES = ['style-src', 'style-src-elem'];

    private readonly ContentSecurityPolicy $policy;

    /** @var list<string> The directives of the policy that get the nonce. */
    private readonly array $nonceDirectives;

    /**
     * PHP-DI's autowiring leaves the optional parameters out: set them with constructorParameter().
     *
     * @param ContentSecurityPolicy|null $policy Default: ContentSecurityPolicy::defaults().
     * @param bool $reportOnly Send the policy as Content-Security-Policy-Report-Only: browsers report
     *        what it would block and block nothing.
     * @param bool $nonceStyles Add the nonce to `style-src` too. Browsers then ignore its
     *        `'unsafe-inline'`: every `<style>` needs the nonce and no `style=""` attribute applies.
     *
     * @throws InvalidArgumentException If the policy is empty or already holds a nonce.
     */
    public function __construct(
        private readonly Twig $twig,
        ?ContentSecurityPolicy $policy = null,
        private readonly bool $reportOnly = false,
        bool $nonceStyles = false,
    ) {
        $this->policy = $policy ?? ContentSecurityPolicy::defaults();

        if ($this->policy->toArray() === []) {
            throw new InvalidArgumentException(
                'The Content-Security-Policy has no directives. Start from ContentSecurityPolicy::defaults().'
            );
        }

        foreach ($this->policy->toArray() as $directive => $sources) {
            foreach ($sources as $source) {
                if (stripos($source, "'nonce-") === 0) {
                    throw new InvalidArgumentException(sprintf(
                        'The Content-Security-Policy directive "%s" holds a nonce. A nonce that does not change'
                        . ' with every response protects nothing: leave it out, the middleware adds one per'
                        . ' request.',
                        $directive
                    ));
                }
            }
        }

        // Not a directive the policy lacks: adding it would end its fall back to default-src. Not one that
        // is 'none' either: the nonce would turn "nothing" into "whatever has the nonce".
        $this->nonceDirectives = array_values(array_filter(
            [...self::SCRIPT_DIRECTIVES, ...($nonceStyles ? self::STYLE_DIRECTIVES : [])],
            function (string $directive): bool {
                $sources = $this->policy->sources($directive);

                return $this->policy->has($directive)
                    && !(count($sources) === 1 && ContentSecurityPolicy::isNone($sources[0]));
            }
        ));
    }

    /**
     * @throws LogicException If Twig rendered a template before the `csp_nonce` global was registered.
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        // Made here and never kept on the instance, which serves every request of a long-running worker.
        $nonce = base64_encode(random_bytes(18));

        // Empty, unless this request is handled inside another one, whose pages are still to be rendered.
        $before = $this->twig->getEnvironment()->getGlobals()[self::TWIG_GLOBAL] ?? '';

        $this->setGlobal($nonce);
        try {
            $response = $handler->handle($request->withAttribute(self::REQUEST_ATTRIBUTE, $nonce));
        } finally {
            // Every page of this request is rendered by now; a later one must not be given its nonce.
            $this->setGlobal(is_string($before) ? $before : '');
        }

        // A browser may update a stored response's headers from a 304, and the stored body has another nonce.
        if ($response->getStatusCode() === 304) {
            return $response;
        }

        $header = $this->reportOnly ? self::REPORT_ONLY_HEADER : self::HEADER;

        // Two policies in one response are both enforced, so a controller could only ever narrow this one.
        if (trim($response->getHeaderLine($header)) !== '') {
            return $response;
        }

        $policy = $this->policy;
        foreach ($this->nonceDirectives as $directive) {
            $policy = $policy->withAdded($directive, "'nonce-" . $nonce . "'");
        }

        return $response->withHeader($header, $policy->headerValue());
    }

    private function setGlobal(string $nonce): void
    {
        try {
            $this->twig->getEnvironment()->addGlobal(self::TWIG_GLOBAL, $nonce);
        } catch (LogicException $e) {
            // Twig's own message names neither the cause nor the way out.
            throw new LogicException(sprintf(
                'The Twig global "%s" could not be set: a template was rendered before'
                . ' ContentSecurityPolicyMiddleware first ran, and Twig cannot add a global after that. Create'
                . ' the view with TwigFactory, or register the global where the view is built, with'
                . ' $twig->getEnvironment()->addGlobal(\'%1$s\', \'\').',
                self::TWIG_GLOBAL
            ), 0, $e);
        }
    }
}
