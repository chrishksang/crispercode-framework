<?php

declare(strict_types=1);

namespace CrisperCode\Testing;

use Closure;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Runs several simulated requests through one application instance, the way a
 * long-running worker (FrankenPHP worker mode) does.
 *
 * Under a worker the container and the Slim app are built once and then serve
 * many requests, each with its own session: `session_start()`, handle,
 * `session_write_close()`. Anything a singleton captured during one request
 * (a reference into `$_SESSION`, a value pushed into Twig) is still there for
 * the next visitor. Tests that build a fresh app per request cannot see that
 * class of bug; this harness can, from plain PHPUnit under the CLI.
 *
 * Build the app once, then send requests and name the session each one
 * belongs to:
 *
 *     $app = Bridge::create($container);   // container, middleware, routes: once
 *     $harness = new MultiRequestHarness($app);
 *
 *     $alice = $harness->newSessionId();
 *     $bob = $harness->newSessionId();
 *
 *     $form = $harness->get('/login', $alice);
 *     // ... read the CSRF fields out of (string) $form->getBody() ...
 *     $response = $harness->post('/login', $fieldsFromAlicesForm, $bob);
 *     self::assertSame(400, $response->getStatusCode());
 *
 *     $harness->close();                   // e.g. in tearDown()
 *
 * Around each request the harness selects the session (the ID given, else the
 * request's own session cookie, else a fresh ID as for a first-time visitor),
 * points the `$_GET`, `$_POST`, `$_COOKIE` and `$_SERVER` superglobals at the
 * request, starts the session, calls the app's `handle()` and closes the
 * session. Session data is kept in a private temporary directory, so coming
 * back to an earlier ID sees what that session stored. No cookies or headers
 * are sent and nothing is printed.
 *
 * Everything the harness changes (session ini settings, session ID,
 * `$_SESSION`, the other superglobals) is put back when the request returns,
 * including a session that was already open, so it can share a test run with
 * tests that use sessions themselves. A session save handler installed with
 * `session_set_save_handler()` is left in place and used as it is.
 *
 * The app must be resolved lazily, as it is in production: a service that
 * needs an open session when it is constructed (`Slim\Csrf\Guard`,
 * `AuthService`) has to be created by the container during a request, not by
 * the test beforehand.
 *
 * If the app's worker loop does more per request than start and close the
 * session (start a timer, reset a service), pass that as `$beforeRequest`; it
 * runs after `session_start()` and before the app handles the request.
 */
final class MultiRequestHarness
{
    /**
     * Settings that let a session start under the CLI without emitting a
     * cookie or cache headers, and that accept the IDs the caller chooses.
     */
    private const array SESSION_INI = [
        'session.use_cookies' => '0',
        'session.cache_limiter' => '',
        'session.use_strict_mode' => '0',
        'session.gc_probability' => '0',
    ];

    private ?Closure $beforeRequest;

    private ?string $savePath = null;

    private ?string $lastSessionId = null;

    /**
     * @param RequestHandlerInterface $app The application, built once. A `Slim\App` works as it is.
     * @param (callable(ServerRequestInterface): void)|null $beforeRequest Extra per-request work
     *        from the app's worker loop, run once the session is open.
     */
    public function __construct(
        private readonly RequestHandlerInterface $app,
        ?callable $beforeRequest = null,
    ) {
        $this->beforeRequest = $beforeRequest === null ? null : Closure::fromCallable($beforeRequest);
    }

    public function __destruct()
    {
        $this->close();
    }

    /**
     * Sends a GET request.
     *
     * @param string $uri Path with optional query string, or a full URL.
     * @param string|null $sessionId Session to run in; null means a visitor with no session cookie.
     * @param array<string, string> $headers Extra request headers.
     */
    public function get(string $uri, ?string $sessionId = null, array $headers = []): ResponseInterface
    {
        return $this->request($this->createRequest('GET', $uri, $headers), $sessionId);
    }

    /**
     * Sends a form POST (`application/x-www-form-urlencoded`).
     *
     * @param string $uri Path with optional query string, or a full URL.
     * @param array<string, mixed> $form Form fields.
     * @param string|null $sessionId Session to run in; null means a visitor with no session cookie.
     * @param array<string, string> $headers Extra request headers.
     */
    public function post(string $uri, array $form = [], ?string $sessionId = null, array $headers = []): ResponseInterface
    {
        $request = $this->createRequest('POST', $uri, $headers)
            ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
            ->withParsedBody($form);
        $request->getBody()->write(http_build_query($form));
        $request->getBody()->rewind();

        return $this->request($request, $sessionId);
    }

    /**
     * Sends any PSR-7 request through the app inside a session.
     *
     * The session is `$sessionId` if given, else the one named by the
     * request's session cookie, else a fresh one.
     */
    public function request(ServerRequestInterface $request, ?string $sessionId = null): ResponseInterface
    {
        $cookieName = (string) session_name();
        $cookies = $request->getCookieParams();

        if ($sessionId === null && isset($cookies[$cookieName]) && is_string($cookies[$cookieName])) {
            $sessionId = $cookies[$cookieName];
        }

        if ($sessionId === null) {
            // A first visit: PHP would mint an ID, and the request carries no cookie.
            $sessionId = $this->newSessionId();
        } else {
            self::assertValidSessionId($sessionId);
            $request = $request->withCookieParams([$cookieName => $sessionId] + $cookies);
        }

        $state = $this->openSession($sessionId);
        try {
            $_GET = $request->getQueryParams();
            $parsedBody = $request->getParsedBody();
            $_POST = is_array($parsedBody) ? $parsedBody : [];
            $_COOKIE = $request->getCookieParams();
            $_SERVER = array_merge($_SERVER, $request->getServerParams());

            if ($this->beforeRequest instanceof Closure) {
                ($this->beforeRequest)($request);
            }

            return $this->app->handle($request);
        } finally {
            if (session_status() === PHP_SESSION_ACTIVE) {
                // The app may have regenerated the ID (login); report the one the visitor now holds.
                $this->lastSessionId = (string) session_id();
                session_write_close();
            }
            $this->restore($state);
        }
    }

    /**
     * Returns a new, unused session ID.
     */
    public function newSessionId(): string
    {
        return bin2hex(random_bytes(16));
    }

    /**
     * The session ID in effect at the end of the most recent request: the
     * fresh ID when none was given, or the new one if the app regenerated it.
     */
    public function lastSessionId(): ?string
    {
        return $this->lastSessionId;
    }

    /**
     * Reads what a session has stored, without running a request.
     *
     * @return array<array-key, mixed>
     */
    public function sessionData(string $sessionId): array
    {
        self::assertValidSessionId($sessionId);

        $state = $this->openSession($sessionId);
        try {
            /** @var array<array-key, mixed> $data */
            $data = $_SESSION;

            return $data;
        } finally {
            session_abort();
            $this->restore($state);
        }
    }

    /**
     * Deletes the stored sessions. Called on destruction too; the harness can
     * still be used afterwards and starts again with no sessions.
     */
    public function close(): void
    {
        if ($this->savePath === null) {
            return;
        }

        foreach (glob($this->savePath . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->savePath);
        $this->savePath = null;
    }

    /**
     * @param array<string, string> $headers
     */
    private function createRequest(string $method, string $uri, array $headers): ServerRequestInterface
    {
        $parts = parse_url($uri);
        if ($parts === false) {
            throw new InvalidArgumentException(sprintf('Invalid request URI "%s".', $uri));
        }

        $path = $parts['path'] ?? '/';
        $query = $parts['query'] ?? '';
        $host = $parts['host'] ?? 'localhost';

        $serverParams = [
            'REQUEST_METHOD' => $method,
            'REQUEST_URI' => $query === '' ? $path : $path . '?' . $query,
            'QUERY_STRING' => $query,
            'HTTP_HOST' => $host,
            'SERVER_NAME' => $host,
            'REMOTE_ADDR' => '127.0.0.1',
        ];

        $request = (new ServerRequestFactory())->createServerRequest($method, $uri, $serverParams);
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        return $request;
    }

    /**
     * Captures the global state, then starts the given session from the
     * private store.
     *
     * @return array{
     *     ini: array<string, string>,
     *     sessionId: string,
     *     sessionActive: bool,
     *     hadSession: bool,
     *     session: array<array-key, mixed>,
     *     get: array<array-key, mixed>,
     *     post: array<array-key, mixed>,
     *     cookie: array<array-key, mixed>,
     *     server: array<array-key, mixed>
     * }
     */
    private function openSession(string $sessionId): array
    {
        $state = [
            'ini' => [],
            'sessionId' => (string) session_id(),
            'sessionActive' => session_status() === PHP_SESSION_ACTIVE,
            'hadSession' => isset($_SESSION),
            'session' => $_SESSION ?? [],
            'get' => $_GET,
            'post' => $_POST,
            'cookie' => $_COOKIE,
            'server' => $_SERVER,
        ];

        if ($state['sessionActive']) {
            // Session settings cannot change while one is open. Park the
            // caller's session; restore() reopens it.
            session_write_close();
        }

        try {
            $settings = self::SESSION_INI;
            if (ini_get('session.save_handler') === 'files') {
                $settings['session.save_path'] = $this->savePath();
            }

            foreach ($settings as $name => $value) {
                $previous = ini_set($name, $value);
                if ($previous === false) {
                    throw new RuntimeException(sprintf(
                        'Could not set %s. Session settings cannot be changed once output has started.',
                        $name
                    ));
                }
                $state['ini'][$name] = $previous;
            }

            session_id($sessionId);
            if (!session_start()) {
                throw new RuntimeException('Could not start the simulated session.');
            }
        } catch (\Throwable $e) {
            $this->restore($state);
            throw $e;
        }

        $this->lastSessionId = $sessionId;

        return $state;
    }

    /**
     * Puts back everything openSession() and the request changed.
     *
     * @param array{
     *     ini: array<string, string>,
     *     sessionId: string,
     *     sessionActive: bool,
     *     hadSession: bool,
     *     session: array<array-key, mixed>,
     *     get: array<array-key, mixed>,
     *     post: array<array-key, mixed>,
     *     cookie: array<array-key, mixed>,
     *     server: array<array-key, mixed>
     * } $state
     */
    private function restore(array $state): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_abort();
        }

        foreach ($state['ini'] as $name => $value) {
            ini_set($name, $value);
        }

        $_GET = $state['get'];
        $_POST = $state['post'];
        $_COOKIE = $state['cookie'];
        $_SERVER = $state['server'];

        session_id($state['sessionId']);
        if ($state['sessionActive']) {
            session_start();
        }

        if ($state['hadSession']) {
            // Reassigned even after reopening, so references the caller's
            // code holds into its session data stay attached.
            $_SESSION = $state['session'];
        } else {
            unset($_SESSION);
        }
    }

    private function savePath(): string
    {
        if ($this->savePath === null || !is_dir($this->savePath)) {
            $path = sys_get_temp_dir() . '/crispercode-harness-' . bin2hex(random_bytes(8));
            if (!mkdir($path, 0700, true) && !is_dir($path)) {
                throw new RuntimeException(sprintf('Could not create the session directory "%s".', $path));
            }
            $this->savePath = $path;
        }

        return $this->savePath;
    }

    private static function assertValidSessionId(string $sessionId): void
    {
        if (preg_match('/\A[A-Za-z0-9,-]{1,128}\z/', $sessionId) !== 1) {
            throw new InvalidArgumentException(
                'A session ID may contain only letters, digits, "," and "-", and at most 128 characters.'
            );
        }
    }
}
