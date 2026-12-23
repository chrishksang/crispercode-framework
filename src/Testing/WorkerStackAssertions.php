<?php

declare(strict_types=1);

namespace CrisperCode\Testing;

use Closure;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\App;
use Slim\Csrf\Guard;
use Throwable;

/**
 * Checks that an app's real middleware stack keeps CSRF tokens and forms
 * right when one app instance serves many sessions, as under a long-running
 * worker. A failed check throws WorkerStackAssertionFailed, saying what was
 * sent, what came back and what is probably mis-wired.
 *
 * It does not depend on PHPUnit, so a test whose only content is a check
 * declares `$this->expectNotToPerformAssertions()`. How to use it is in the
 * README, under "Checking the app's own stack".
 */
final class WorkerStackAssertions
{
    private const string SEE = ' See "Running under a long-running worker" in the framework README.';

    private const string ADD_RESET = ' CrisperCode\\Middleware\\RequestResetMiddleware is probably not registered,'
        . ' or not in the right place: call $app->add(RequestResetMiddleware::class) straight after'
        . ' $app->add(Guard::class) and before $app->add(ErrorMiddleware::class).' . self::SEE;

    private const string SHARED_TOKENS = 'Every session shares one set of CSRF tokens: the guard is still bound to'
        . ' the session of the request that constructed it.' . self::ADD_RESET;

    private readonly Closure $isCsrfRejection;

    /** @var App<covariant ContainerInterface|null> The app of the check that is running. */
    private App $app;

    private MultiRequestHarness $harness;

    /** The running check and the request it sent last, for the failure message. */
    private string $check = '';

    private string $sent = '';

    /**
     * @param Closure(): App<covariant ContainerInterface|null> $appFactory Builds the app as production
     *        does: container, middleware, routes. Called once per check, because a check only means
     *        something on an app that has served nothing yet. Its container must define `Slim\Csrf\Guard`.
     * @param string $formUri A page a logged-out visitor can GET that renders a form with the CSRF fields.
     * @param string $postUri Where that form is POSTed to.
     * @param (Closure(ResponseInterface): bool)|null $isCsrfRejection Whether a response is the guard's
     *        rejection. Default: status 400. Any other response below 500 counts as the form being accepted.
     * @param (Closure(App<covariant ContainerInterface|null>, ServerRequestInterface): void)|null $beforeRequest
     *        What the app's worker loop does per request besides starting and closing the session.
     * @param array<string, string> $headers Sent with every request.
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

    /**
     * @throws WorkerStackAssertionFailed
     */
    public function assertAll(): void
    {
        $this->assertFormsWorkAfterFailurePageFirst();
        $this->assertTokensAreBoundToTheirSession();
        $this->assertFailurePageDoesNotLeakTokens();
    }

    /**
     * The first thing the app renders is the guard's failure page; a form rendered afterwards still has its
     * CSRF fields and can be submitted.
     *
     * @throws WorkerStackAssertionFailed
     */
    public function assertFormsWorkAfterFailurePageFirst(): void
    {
        $this->check('forms work after a failure page is rendered first', function (): void {
            $this->expectRejected($this->send('POST', $this->postUri, 'with no token, as the first request'));

            $visitor = $this->harness->newSessionId();
            $form = $this->send('GET', $this->formUri, 'in a new session, after a rejected POST', $visitor);
            $token = $this->token(
                $form,
                'The first template the app rendered was the failure page, the csrf Twig global was not registered'
                . ' by then, and Twig cannot add one afterwards. Either the view is not built with TwigFactory or'
                . " something, such as the worker loop, empties Twig's globals." . self::ADD_RESET
            );

            $this->expectAccepted(
                $this->send('POST', $this->postUri, 'in that session with the token from that form', $visitor, $token)
            );
        });
    }

    /**
     * A token is accepted in the session it was issued to, and neither in another nor without one.
     *
     * @throws WorkerStackAssertionFailed
     */
    public function assertTokensAreBoundToTheirSession(): void
    {
        $this->check('tokens are bound to their session', function (): void {
            $first = $this->harness->newSessionId();
            $second = $this->harness->newSessionId();
            $token = $this->token($this->send('GET', $this->formUri, 'in a new session', $first));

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
     *
     * @throws WorkerStackAssertionFailed
     */
    public function assertFailurePageDoesNotLeakTokens(): void
    {
        $this->check('failure page does not leak tokens', function (): void {
            $token = $this->token(
                $this->send('GET', $this->formUri, 'in a new session', $this->harness->newSessionId())
            );
            $madeUp = array_combine(array_keys($token), ['unknown', 'wrong']);

            $page = $this->send(
                'POST',
                $this->postUri,
                'in a second session with a made-up token',
                $this->harness->newSessionId(),
                $madeUp
            );

            $this->expectRejected($page);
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
     * Runs one check on an app that has served nothing yet.
     *
     * @param Closure(): void $sequence
     */
    private function check(string $name, Closure $sequence): void
    {
        $app = $this->app = ($this->appFactory)();
        $beforeRequest = $this->beforeRequest;
        $this->harness = new MultiRequestHarness(
            $app,
            $beforeRequest instanceof Closure
                ? static fn (ServerRequestInterface $request) => $beforeRequest($app, $request)
                : null
        );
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
        $this->sent = sprintf('Worker stack check "%s" failed: %s %s %s', $this->check, $method, $uri, $how);

        try {
            return $method === 'GET'
                ? $this->harness->get($uri, $sessionId, $this->headers)
                : $this->harness->post($uri, $form, $sessionId, $this->headers);
        } catch (Throwable $e) {
            throw new WorkerStackAssertionFailed(sprintf(
                '%s threw %s instead of returning a response: %s. If the app threw it, the error middleware is'
                . ' not the outermost one: $app->add(ErrorMiddleware::class) must come last, after'
                . ' $app->add(RequestResetMiddleware::class).' . self::SEE,
                $this->sent,
                $e::class,
                $e->getMessage()
            ), 0, $e);
        }
    }

    private function expectRejected(ResponseInterface $response, ?string $cause = null): void
    {
        if (!($this->isCsrfRejection)($response)) {
            throw $this->failure(
                $response,
                'a CSRF rejection',
                $cause ?? 'Either Slim\\Csrf\\Guard is not in the middleware stack for this URL, or the app answers'
                . ' a rejected form differently: say how with $isCsrfRejection.'
            );
        }
    }

    private function expectAccepted(ResponseInterface $response): void
    {
        if (($this->isCsrfRejection)($response) || $response->getStatusCode() >= 500) {
            throw $this->failure(
                $response,
                'the form to be accepted (neither a CSRF rejection nor a 5xx)',
                'The token was not valid in its own session, or $isCsrfRejection also matches what this URL'
                . ' answers to a form the guard let through.' . self::ADD_RESET
            );
        }
    }

    /**
     * @return array<string, string> The CSRF fields of the form in the response.
     */
    private function token(ResponseInterface $response, ?string $cause = null): array
    {
        $fields = $this->csrfFields((string) $response->getBody());
        if (in_array('', $fields, true)) {
            throw $this->failure(
                $response,
                sprintf('a form with non-empty "%s" hidden inputs', implode('" and "', array_keys($fields))),
                $cause ?? 'Check that $formUri is a page a logged-out visitor can open and that it prints the csrf'
                . ' hidden inputs.'
            );
        }

        return $fields;
    }

    private function failure(ResponseInterface $response, string $expected, string $cause): WorkerStackAssertionFailed
    {
        if ($response->getStatusCode() >= 500) {
            $cause = 'The app failed the request; its log has the exception. If that names a Twig global, a'
                . ' template was rendered before RequestResetMiddleware first ran: see "Twig globals" in the'
                . ' framework README.';
        }

        return new WorkerStackAssertionFailed(sprintf(
            '%s answered HTTP %d; expected %s. %s',
            $this->sent,
            $response->getStatusCode(),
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
        try {
            // Only ever called after a request, so this is the guard that request built, not a new one.
            $guard = $this->app->getContainer()?->get(Guard::class);
        } catch (Throwable $e) {
            $guard = $e;
        }
        if (!$guard instanceof Guard) {
            throw new WorkerStackAssertionFailed(
                'Slim\\Csrf\\Guard could not be taken from the app\'s container after a request. The app must have'
                . ' a container that defines Guard::class, and the guard must be in its middleware stack.',
                0,
                $guard instanceof Throwable ? $guard : null
            );
        }

        $fields = [$guard->getTokenNameKey() => '', $guard->getTokenValueKey() => ''];
        preg_match_all('/<input\b[^>]*>/i', $html, $inputs);
        foreach ($inputs[0] as $input) {
            $attributes = [];
            preg_match_all('/\b(name|value)\s*=\s*(["\'])(.*?)\2/is', $input, $matches, PREG_SET_ORDER);
            foreach ($matches as $match) {
                $attributes[strtolower($match[1])] = html_entity_decode($match[3], ENT_QUOTES | ENT_HTML5);
            }
            $name = $attributes['name'] ?? '';
            if (($fields[$name] ?? null) === '') {
                $fields[$name] = $attributes['value'] ?? '';
            }
        }

        return $fields;
    }
}
