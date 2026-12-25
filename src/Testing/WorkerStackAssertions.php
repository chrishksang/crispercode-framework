<?php

declare(strict_types=1);

namespace CrisperCode\Testing;

use Closure;
use CrisperCode\Config\FrameworkConfig;
use CrisperCode\Middleware\ContentSecurityPolicyMiddleware;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\App;
use Slim\Csrf\Guard;
use Throwable;

/**
 * Checks that an app's real middleware stack keeps CSRF tokens and forms right
 * when one app instance serves many sessions, as under a long-running worker,
 * and that RequestResetMiddleware is where it has to be. Every check throws
 * WorkerStackAssertionFailed when it fails. See docs/workers.md.
 */
final class WorkerStackAssertions
{
    private const string SEE = ' See docs/workers.md in crispercode/framework.';

    private const string ADD_RESET = ' CrisperCode\\Middleware\\RequestResetMiddleware is probably not registered,'
        . ' or not in the right place: call $app->add(RequestResetMiddleware::class) straight after'
        . ' $app->add(Guard::class) and before $app->add(ErrorMiddleware::class).' . self::SEE;

    private const string SHARED_TOKENS = 'Every session shares one set of CSRF tokens: the guard is still bound to'
        . ' the session of the request that constructed it.' . self::ADD_RESET;

    private const string NOT_REGISTERED = 'the csrf Twig global was not registered by then, and Twig cannot add one'
        . ' afterwards. Either the view is not built with TwigFactory or something, such as the worker loop, empties'
        . " Twig's globals." . self::ADD_RESET;

    private const string GLOBAL_LOST = 'On an app that had served nothing this page had them, so the difference is'
        . ' that the first template rendered was the failure page: ' . self::NOT_REGISTERED;

    private const string FAILED_AFTER_FAILURE_PAGE = 'On an app that had served nothing this page was answered'
        . ' with HTTP 200, so the difference is that the first template rendered was the failure page. The app\'s'
        . ' log has the exception. If it is CsrfMiddleware\'s, ' . self::NOT_REGISTERED;

    private const string CHECK_FORM_URI = 'Check $formUri: it must be a page that a visitor who is not logged in can'
        . ' GET, answered with HTTP 200 and a form that has the two CSRF hidden inputs.';

    private const string CHECK_POST_URI = 'Check $postUri: it must be the URL that the form at $formUri is POSTed to.';

    private const string NO_GUARD = 'Slim\\Csrf\\Guard could not be taken from the app\'s container after a request.'
        . ' The app must have a container that defines Guard::class, and the guard must be in its middleware stack.';

    private const string ERROR_LAST = ' $app->add(ErrorMiddleware::class) must come after'
        . ' $app->add(Guard::class) and $app->add(RequestResetMiddleware::class); only'
        . ' ContentSecurityPolicyMiddleware may be added after it. An error middleware of the app\'s own that rethrows'
        . ' in development has the same effect: build the app for another environment in the factory.' . self::SEE;

    private const string DEVELOPMENT = 'The app is built for the development environment, where the framework\'s'
        . ' ErrorMiddleware rethrows what it catches: build it for another environment in the factory.';

    private const string NO_SUCH_PAGE = '/worker-stack-check-no-such-page';

    private const string POLICY_LAST = '$app->add(ContentSecurityPolicyMiddleware::class) must come after'
        . ' $app->add(ErrorMiddleware::class). See docs/content-security-policy.md in crispercode/framework.';

    private const string FAILURE_PAGE_FIRST = 'forms work after a failure page is rendered first';

    private readonly Closure $isCsrfRejection;

    /** @var App<covariant ContainerInterface|null> */
    private App $app;

    private MultiRequestHarness $harness;

    /** The running check and the request it sent last, for the failure message. */
    private string $check = '';

    private string $sent = '';

    /** While set, a request's session is closed again before the app handles it. */
    private bool $closeSessionFirst = false;

    /**
     * @param Closure(): App<covariant ContainerInterface|null> $appFactory Builds the app as production
     *        does: container, middleware, routes, and no session. Called at least once per check, as each
     *        needs an app that has served nothing yet. Its container must define `Slim\Csrf\Guard`.
     * @param string $formUri A page a logged-out visitor can GET that renders a form with the CSRF fields.
     * @param string $postUri Where that form is POSTed to.
     * @param (Closure(ResponseInterface): bool)|null $isCsrfRejection Whether a response is the guard's
     *        rejection. Default: status 400. Any other response counts as the form being accepted, unless it
     *        is a 404, a 405 or a 5xx.
     * @param (Closure(App<covariant ContainerInterface|null>, ServerRequestInterface): void)|null $beforeRequest
     *        What the app's worker loop does per request besides starting and closing the session.
     * @param array<string, string> $headers Sent with every request, for an app whose answer to a rejected
     *        form depends on them (a redirect unless the request comes from HTMX, say).
     */
    public function __construct(
        private readonly Closure $appFactory,
        private readonly string $formUri,
        private readonly string $postUri,
        ?Closure $isCsrfRejection = null,
        private readonly ?Closure $beforeRequest = null,
        private readonly array $headers = [],
    ) {
        $this->isCsrfRejection = $isCsrfRejection
            ?? static fn (ResponseInterface $response): bool => $response->getStatusCode() === 400;
    }

    public function assertAll(): void
    {
        $this->assertFormsWorkAfterFailurePageFirst();
        $this->assertTokensAreBoundToTheirSession();
        $this->assertFailurePageDoesNotLeakTokens();
        $this->assertErrorPagesCarryThePolicy();
        // Last: it passes on any error response, which says most once the others have shown the stack works.
        $this->assertResetRunsInsideErrorMiddleware();
    }

    /**
     * The first thing the app renders is the guard's failure page; a form rendered afterwards still has its
     * CSRF fields and can be submitted.
     */
    public function assertFormsWorkAfterFailurePageFirst(): void
    {
        // On an app of its own: a form that lacks its fields below can then only be down to what came first.
        $this->check(self::FAILURE_PAGE_FIRST, function (): void {
            $this->token($this->send('GET', $this->formUri, 'as the first request'));
        });

        $this->check(self::FAILURE_PAGE_FIRST, function (): void {
            $this->expectTokenlessPostRejected('with no token, as the first request');

            $visitor = $this->harness->newSessionId();
            $form = $this->send('GET', $this->formUri, 'in a new session, after a rejected POST', $visitor);
            $token = $this->token($form, afterFailurePage: true);

            $this->expectAccepted(
                $this->send('POST', $this->postUri, 'in that session with the token from that form', $visitor, $token)
            );
        });
    }

    /**
     * A token is accepted in the session it was issued to, and neither in another nor without one.
     */
    public function assertTokensAreBoundToTheirSession(): void
    {
        $this->check('tokens are bound to their session', function (): void {
            $first = $this->harness->newSessionId();
            $second = $this->harness->newSessionId();
            $token = $this->token($this->send('GET', $this->formUri, 'in a new session', $first));
            $this->expectTokenlessPostRejected();

            // The rejections come first: a guard that is not in persistent mode spends a token it accepts.
            $this->expectRejected(
                $this->send('POST', $this->postUri, 'in a second session with the first one\'s token', $second, $token),
                self::SHARED_TOKENS
            );
            $this->expectRejected(
                $this->send('POST', $this->postUri, 'with a session\'s token and no session cookie', null, $token),
                self::SHARED_TOKENS
            );
            $this->expectAccepted(
                $this->send('POST', $this->postUri, 'in the session its token was issued to', $first, $token)
            );
        });
    }

    /**
     * The failure page shown to one session does not carry a token issued to another.
     */
    public function assertFailurePageDoesNotLeakTokens(): void
    {
        $this->check('failure page does not leak tokens', function (): void {
            $token = $this->token(
                $this->send('GET', $this->formUri, 'in a new session', $this->harness->newSessionId())
            );
            $this->expectTokenlessPostRejected();
            $madeUp = array_combine(array_keys($token), ['unknown', 'wrong']);

            $page = $this->send(
                'POST',
                $this->postUri,
                'in a second session with a made-up token',
                $this->harness->newSessionId(),
                $madeUp
            );

            $this->expectRejected($page, 'The same URL did reject a form with no token.');
            $body = (string) $page->getBody();
            foreach ($token as $part) {
                if (str_contains($body, $part)) {
                    throw $this->failure(
                        $page,
                        "a page without the first session's token",
                        'The failure page was rendered with the csrf Twig global of an earlier request.'
                        . self::ADD_RESET
                    );
                }
            }
        });
    }

    /**
     * If pages carry a Content-Security-Policy with a nonce, so does the page for a URL that does not exist.
     */
    public function assertErrorPagesCarryThePolicy(): void
    {
        $this->check('error pages carry the Content-Security-Policy', function (): void {
            $headers = [ContentSecurityPolicyMiddleware::HEADER, ContentSecurityPolicyMiddleware::REPORT_ONLY_HEADER];
            $page = $this->send('GET', $this->formUri, 'in a new session');
            foreach ($headers as $header) {
                if (!str_contains($page->getHeaderLine($header), "'nonce-")) {
                    continue;
                }

                $missing = $this->send('GET', self::NO_SUCH_PAGE, 'as a page that does not exist');
                if (!$missing->hasHeader($header)) {
                    throw $this->failure($missing, "the {$header} header that {$this->formUri} has", self::POLICY_LAST);
                }
            }
        });
    }

    /**
     * A request that arrives with no session open gets the app's error response: RequestResetMiddleware ran
     * before the guard and failed inside the error middleware. Needs an app that is not built for development.
     */
    public function assertResetRunsInsideErrorMiddleware(): void
    {
        $this->check('the reset runs inside the error middleware', function (): void {
            // The guard is built during the first request, and needs a session then wherever the reset is.
            $this->token($this->send('GET', $this->formUri, 'in a new session'));

            $this->closeSessionFirst = true;
            try {
                $response = $this->dispatch('GET', $this->formUri, 'with its session closed before the app runs');
            } catch (Throwable $e) {
                throw $this->escaped(
                    $e,
                    'Binding the guard to a session that is not open has to fail, and nothing turned that into an'
                    . ' error response: RequestResetMiddleware is outside the error middleware.' . self::ERROR_LAST
                );
            } finally {
                $this->closeSessionFirst = false;
            }

            if ($response->getStatusCode() < 500) {
                throw $this->failure(
                    $response,
                    "the app's error response (HTTP 5xx), as no session was open",
                    'Nothing tried to bind the guard to the session of this request, so it would have used the'
                    . ' tokens of the request before.' . self::ADD_RESET
                );
            }
        });
    }

    /**
     * Runs one sequence of requests on an app that has served nothing yet.
     *
     * @param Closure(): void $sequence
     */
    private function check(string $name, Closure $sequence): void
    {
        try {
            $app = $this->app = ($this->appFactory)();
        } catch (Throwable $e) {
            throw new WorkerStackAssertionFailed(sprintf(
                'Worker stack check "%s" could not start: the app factory threw %s: %s. The factory must build the'
                . ' app without starting a session and without creating the services that need one, such as'
                . ' Slim\\Csrf\\Guard and AuthService: the container creates those during a request.',
                $name,
                $e::class,
                rtrim($e->getMessage(), '.')
            ), 0, $e);
        }

        $this->harness = new MultiRequestHarness($app, function (ServerRequestInterface $request) use ($app): void {
            if ($this->beforeRequest instanceof Closure) {
                ($this->beforeRequest)($app, $request);
            }
            // After the caller's hook, which may itself need the session.
            if ($this->closeSessionFirst) {
                session_write_close();
            }
        });
        $this->check = $name;

        try {
            $sequence();
        } finally {
            $this->harness->close();
        }
    }

    /**
     * @param array<string, string> $form
     */
    private function send(
        string $method,
        string $uri,
        string $how,
        ?string $sessionId = null,
        array $form = [],
    ): ResponseInterface {
        try {
            return $this->dispatch($method, $uri, $how, $sessionId, $form);
        } catch (Throwable $e) {
            throw $this->escaped(
                $e,
                'If the app threw it, it was thrown outside the error middleware.' . self::ERROR_LAST
            );
        }
    }

    /**
     * As send(), but what the app throws is not caught.
     *
     * @param array<string, string> $form
     */
    private function dispatch(
        string $method,
        string $uri,
        string $how,
        ?string $sessionId = null,
        array $form = [],
    ): ResponseInterface {
        $this->sent = sprintf('Worker stack check "%s" failed: %s %s %s', $this->check, $method, $uri, $how);

        return $method === 'GET'
            ? $this->harness->get($uri, $sessionId, $this->headers)
            : $this->harness->post($uri, $form, $sessionId, $this->headers);
    }

    private function escaped(Throwable $e, string $cause): WorkerStackAssertionFailed
    {
        return new WorkerStackAssertionFailed(sprintf(
            '%s threw %s instead of returning a response: %s. %s',
            $this->sent,
            $e::class,
            rtrim($e->getMessage(), '.'),
            $this->builtForDevelopment() ? self::DEVELOPMENT : $cause
        ), 0, $e);
    }

    private function builtForDevelopment(): bool
    {
        try {
            $config = $this->app->getContainer()?->get(FrameworkConfig::class);
        } catch (Throwable) {
            return false;
        }

        return $config instanceof FrameworkConfig && $config->isDevelopment();
    }

    /**
     * Any guard rejects a form with no token, so this shows whether $isCsrfRejection recognises this app's
     * rejection. Later failures to reject can then be put down to the wiring.
     */
    private function expectTokenlessPostRejected(string $how = 'with no token'): void
    {
        $response = $this->send('POST', $this->postUri, $how);
        if (($this->isCsrfRejection)($response)) {
            return;
        }

        $status = $response->getStatusCode();
        throw $this->failure(
            $response,
            'a CSRF rejection, as $isCsrfRejection describes it',
            in_array($status, [404, 405], true) ? self::CHECK_POST_URI : sprintf(
                'Any guard rejects a form with no token. If this is how the app answers a rejected form, pass'
                . ' isCsrfRejection: static fn (ResponseInterface $response): bool => $response->getStatusCode()'
                . ' === %d (and headers, if the answer depends on them). If it is not, Slim\\Csrf\\Guard is not in'
                . ' the middleware stack for $postUri.',
                $status
            )
        );
    }

    private function expectRejected(ResponseInterface $response, string $cause): void
    {
        if (!($this->isCsrfRejection)($response)) {
            throw $this->failure($response, 'a CSRF rejection', $cause);
        }
    }

    private function expectAccepted(ResponseInterface $response): void
    {
        $rejected = ($this->isCsrfRejection)($response);
        $status = $response->getStatusCode();

        if (!$rejected && in_array($status, [404, 405], true)) {
            throw $this->failure($response, 'the form to be accepted', self::CHECK_POST_URI);
        }

        if ($rejected || $status >= 500) {
            throw $this->failure(
                $response,
                'the form to be accepted (neither a CSRF rejection nor a 5xx)',
                'The token was not valid in its own session, or $isCsrfRejection also matches what this URL'
                . ' answers to a form the guard let through.' . self::ADD_RESET
            );
        }
    }

    /**
     * @param bool $afterFailurePage Whether the page is known to print the fields on an app that has served nothing.
     *
     * @return array<string, string> The CSRF fields of the form in the response.
     */
    private function token(ResponseInterface $response, bool $afterFailurePage = false): array
    {
        if ($response->getStatusCode() !== 200) {
            throw $this->failure(
                $response,
                'the page with the form (HTTP 200)',
                self::CHECK_FORM_URI,
                $afterFailurePage ? self::FAILED_AFTER_FAILURE_PAGE : null
            );
        }

        $fields = $this->csrfFields((string) $response->getBody());
        if (in_array('', $fields, true)) {
            throw $this->failure(
                $response,
                sprintf('a form with non-empty "%s" hidden inputs', implode('" and "', array_keys($fields))),
                $afterFailurePage ? self::GLOBAL_LOST : self::CHECK_FORM_URI
            );
        }

        return $fields;
    }

    private function failure(
        ResponseInterface $response,
        string $expected,
        string $cause,
        ?string $causeOfServerError = null,
    ): WorkerStackAssertionFailed {
        $status = $response->getStatusCode();
        if ($status >= 500) {
            $cause = $causeOfServerError
                ?? 'The app failed the request; its log has the exception. If that names a Twig global, a'
                . ' template was rendered before RequestResetMiddleware first ran: see'
                . ' "Twig globals" in docs/workers.md in crispercode/framework.';
        }

        return new WorkerStackAssertionFailed(sprintf(
            '%s answered HTTP %d%s; expected %s. %s',
            $this->sent,
            $status,
            $response->hasHeader('Location') ? ' (Location: ' . $response->getHeaderLine('Location') . ')' : '',
            $expected,
            $cause
        ));
    }

    /**
     * Reads the guard's two hidden inputs out of a page; a field the page lacks comes back empty.
     *
     * @return array<string, string> Field name => value, token name first.
     */
    private function csrfFields(string $html): array
    {
        $guard = $this->guard();
        $fields = [$guard->getTokenNameKey() => '', $guard->getTokenValueKey() => ''];

        preg_match_all('/<input\b[^>]*>/i', $html, $inputs);
        foreach ($inputs[0] as $input) {
            $attributes = [];
            // The lookbehind keeps data-name and data-value out; a value may be quoted either way or not at all.
            preg_match_all(
                '/(?<![\w-])(name|value)\s*=\s*(?|"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))/i',
                $input,
                $matches,
                PREG_SET_ORDER
            );
            foreach ($matches as $match) {
                $attributes[strtolower($match[1])] ??= html_entity_decode($match[2], ENT_QUOTES | ENT_HTML5);
            }
            $name = $attributes['name'] ?? '';
            if (($fields[$name] ?? null) === '') {
                $fields[$name] = $attributes['value'] ?? '';
            }
        }

        return $fields;
    }

    /**
     * Only called after a request, so this is the guard that request built and not a new one.
     */
    private function guard(): Guard
    {
        try {
            $guard = $this->app->getContainer()?->get(Guard::class);
        } catch (Throwable $e) {
            throw new WorkerStackAssertionFailed(self::NO_GUARD, 0, $e);
        }

        return $guard instanceof Guard ? $guard : throw new WorkerStackAssertionFailed(self::NO_GUARD);
    }
}
