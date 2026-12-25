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
 * Sends a Content-Security-Policy with a nonce made for the request, which
 * templates get as the `csp_nonce` Twig global and controllers as a request
 * attribute.
 *
 * The app must not call Twig's resetGlobals(), which can bring back the nonce
 * of an earlier request. See docs/content-security-policy.md.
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
     * @param bool $reportOnly Browsers report what the policy would block, and block nothing.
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
                        'The Content-Security-Policy directive "%s" holds a nonce. Leave it out: the middleware'
                        . ' adds one per request, and a fixed one protects nothing.',
                        $directive
                    ));
                }
            }
        }

        // Adding a directive the policy lacks would end its fall back to default-src, and a nonce would turn
        // 'none', or an empty source list, into "whatever has the nonce".
        $this->nonceDirectives = array_values(array_filter(
            [...self::SCRIPT_DIRECTIVES, ...($nonceStyles ? self::STYLE_DIRECTIVES : [])],
            function (string $directive): bool {
                $sources = $this->policy->sources($directive);

                return $sources !== [] && !ContentSecurityPolicy::isNone($sources[0]);
            }
        ));
    }

    /**
     * @throws LogicException If it runs inside ErrorMiddleware, whose pages would go out without the header, or
     *         if Twig rendered a template before the `csp_nonce` global was registered.
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        // A request that has a nonce was handed on by an outer instance, in the right place.
        if (
            $request->getAttribute(ErrorMiddleware::REQUEST_ATTRIBUTE) !== null
            && $request->getAttribute(self::REQUEST_ATTRIBUTE) === null
        ) {
            throw new LogicException(
                'ContentSecurityPolicyMiddleware runs inside ErrorMiddleware, whose pages would have no policy.'
                . ' $app->add(ContentSecurityPolicyMiddleware::class) has to come after'
                . ' $app->add(ErrorMiddleware::class).'
            );
        }

        // Not kept on the instance, which serves every request of a long-running worker.
        $nonce = base64_encode(random_bytes(18));

        // Another request's nonce when this one is handled inside it: its pages are still to be rendered.
        $before = $this->twig->getEnvironment()->getGlobals()[self::TWIG_GLOBAL] ?? '';

        $this->setGlobal($nonce);
        try {
            $response = $handler->handle($request->withAttribute(self::REQUEST_ATTRIBUTE, $nonce));
        } finally {
            // A page rendered after this request must not get its nonce.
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
                . ' ContentSecurityPolicyMiddleware first ran. Create the view with TwigFactory, or register the'
                . ' global where the view is built, with $twig->getEnvironment()->addGlobal(\'%1$s\', \'\').',
                self::TWIG_GLOBAL
            ), 0, $e);
        }
    }
}
