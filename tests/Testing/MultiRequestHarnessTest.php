<?php

declare(strict_types=1);

namespace Tests\CrisperCode\Testing;

use Closure;
use CrisperCode\Testing\MultiRequestHarness;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

class MultiRequestHarnessTest extends TestCase
{
    private const array INI_KEYS = [
        'session.use_cookies',
        'session.cache_limiter',
        'session.use_strict_mode',
        'session.gc_probability',
        'session.save_path',
    ];

    private bool $hadSession = false;

    /** @var array<array-key, mixed> */
    private array $priorSession = [];

    protected function setUp(): void
    {
        $this->hadSession = isset($_SESSION);
        $this->priorSession = $_SESSION ?? [];

        // Other tests may leave a session open; start from a known state.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }

        // Leave $_SESSION as it was found: a later test that expects it to be
        // undefined must not find an empty array here.
        unset($_SESSION);
        if ($this->hadSession) {
            $_SESSION = $this->priorSession;
        }
    }

    public function testEachSessionIdSeesOnlyItsOwnData(): void
    {
        $harness = new MultiRequestHarness($this->counterApp());
        $alice = $harness->newSessionId();
        $bob = $harness->newSessionId();

        self::assertSame('1', (string) $harness->get('/', $alice)->getBody());
        self::assertSame('2', (string) $harness->get('/', $alice)->getBody());
        self::assertSame('1', (string) $harness->get('/', $bob)->getBody());
        // Coming back to the first session continues where it stopped.
        self::assertSame('3', (string) $harness->get('/', $alice)->getBody());
        self::assertSame('2', (string) $harness->get('/', $bob)->getBody());

        self::assertSame(['count' => 3], $harness->sessionData($alice));
        self::assertSame(['count' => 2], $harness->sessionData($bob));
    }

    public function testRequestWithoutSessionGetsAFreshOne(): void
    {
        $harness = new MultiRequestHarness($this->counterApp());

        $visit = function () use ($harness): string {
            self::assertSame('1', (string) $harness->get('/')->getBody());

            return (string) $harness->lastSessionId();
        };
        $first = $visit();
        $second = $visit();

        self::assertNotSame('', $first);
        self::assertNotSame($first, $second);
        // The fresh ID can be used to carry on as that visitor.
        self::assertSame('2', (string) $harness->get('/', $first)->getBody());
    }

    public function testNoSessionIdIsReportedBeforeTheFirstRequest(): void
    {
        self::assertNull((new MultiRequestHarness($this->counterApp()))->lastSessionId());
    }

    public function testSessionCookieOnTheRequestSelectsTheSession(): void
    {
        $harness = new MultiRequestHarness($this->counterApp());
        $id = $harness->newSessionId();
        $harness->get('/', $id);

        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', '/')
            ->withCookieParams([(string) session_name() => $id]);

        self::assertSame('2', (string) $harness->request($request)->getBody());
        self::assertSame($id, $harness->lastSessionId());
    }

    public function testRequestCarriesSessionCookieOnlyForAKnownSession(): void
    {
        $seen = [];
        $app = $this->app(function (ServerRequestInterface $request) use (&$seen): ResponseInterface {
            $seen[] = [
                $request->getCookieParams()[(string) session_name()] ?? null,
                $_COOKIE[(string) session_name()] ?? null,
                session_id(),
            ];

            return new Response();
        });
        $harness = new MultiRequestHarness($app);

        $harness->get('/', 'known-session');
        $harness->get('/');

        self::assertSame(['known-session', 'known-session', 'known-session'], $seen[0]);
        self::assertSame([null, null, $harness->lastSessionId()], $seen[1]);
    }

    /**
     * The effect the harness exists to reproduce: something built once that
     * keeps a reference into $_SESSION is cut off from later sessions, whether
     * or not the test defined $_SESSION before the harness ran.
     */
    #[DataProvider('sessionBeforehandProvider')]
    public function testReferenceTakenInOneRequestIsDetachedFromLaterSessions(bool $definedBeforehand): void
    {
        $this->defineSessionBeforehand($definedBeforehand);
        $harness = new MultiRequestHarness($this->elementReferenceApp());
        $alice = $harness->newSessionId();
        $bob = $harness->newSessionId();

        $harness->get('/one', $alice);
        $harness->get('/two', $bob);
        $harness->get('/three', $alice);

        self::assertSame(['bag' => ['/one']], $harness->sessionData($alice));
        self::assertSame([], $harness->sessionData($bob));
    }

    /**
     * Something built once that keeps a reference to the whole of $_SESSION
     * goes on showing the first visitor's data to everyone after, as it does
     * under a worker. What the test had in $_SESSION beforehand must not
     * change that.
     */
    #[DataProvider('sessionBeforehandProvider')]
    public function testReferenceToTheWholeSessionKeepsShowingTheFirstVisitor(bool $definedBeforehand): void
    {
        $this->defineSessionBeforehand($definedBeforehand);
        $harness = new MultiRequestHarness($this->wholeSessionReferenceApp());
        $alice = $harness->newSessionId();
        $bob = $harness->newSessionId();

        $harness->get('/store', $alice);
        $seenByBob = (string) $harness->get('/read', $bob)->getBody();

        self::assertSame('{"secret":"from-store"}', $seenByBob);
        self::assertSame([], $harness->sessionData($bob));
        self::assertSame($definedBeforehand ? [] : null, $_SESSION ?? null);
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function sessionBeforehandProvider(): array
    {
        return [
            '$_SESSION undefined beforehand' => [false],
            '$_SESSION defined beforehand' => [true],
        ];
    }

    public function testReadingSessionDataDoesNotChangeTheLastSessionId(): void
    {
        $harness = new MultiRequestHarness($this->counterApp());
        $harness->get('/', 'alice');
        $harness->get('/');
        $fresh = $harness->lastSessionId();

        $harness->sessionData('alice');

        self::assertNotSame('alice', $fresh);
        self::assertSame($fresh, $harness->lastSessionId());
    }

    #[DataProvider('appClosesSessionProvider')]
    public function testRegeneratedSessionIdIsReported(bool $appClosesSession): void
    {
        $harness = new MultiRequestHarness($this->app(function () use ($appClosesSession): ResponseInterface {
            $_SESSION['user'] = 7;
            session_regenerate_id(true);
            if ($appClosesSession) {
                session_write_close();
            }

            return new Response();
        }));

        $harness->get('/', 'before-login');
        $after = $harness->lastSessionId();

        self::assertNotNull($after);
        self::assertNotSame('before-login', $after);
        self::assertSame(['user' => 7], $harness->sessionData($after));
        self::assertSame([], $harness->sessionData('before-login'));
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function appClosesSessionProvider(): array
    {
        return [
            'app leaves the session open' => [false],
            'app closes the session itself' => [true],
        ];
    }

    public function testDestroyedSessionReportsTheIdOfItsOwnRequest(): void
    {
        $harness = new MultiRequestHarness($this->app(function (ServerRequestInterface $request): ResponseInterface {
            if ($request->getUri()->getPath() === '/logout') {
                session_destroy();
            }

            return new Response();
        }));

        $harness->get('/', 'earlier-visitor');
        $harness->get('/logout', 'leaving-visitor');

        self::assertSame('leaving-visitor', $harness->lastSessionId());
    }

    /**
     * As PHP does with strict mode on: the destroyed ID is not picked up again.
     */
    public function testSessionStartedAfterDestroyGetsANewId(): void
    {
        $harness = new MultiRequestHarness($this->app(function (): ResponseInterface {
            session_destroy();
            session_start();
            $_SESSION['fresh'] = true;

            return new Response();
        }));

        $harness->get('/', 'signed-out');
        $after = (string) $harness->lastSessionId();

        self::assertNotSame('signed-out', $after);
        self::assertSame(['fresh' => true], $harness->sessionData($after));
        self::assertSame([], $harness->sessionData('signed-out'));
    }

    public function testRequestBuiltWithoutServerParamsStillDescribesItselfInServer(): void
    {
        $seen = [];
        $harness = new MultiRequestHarness($this->app(function () use (&$seen): ResponseInterface {
            $seen = [$_SERVER['REQUEST_METHOD'] ?? null, $_SERVER['REQUEST_URI'] ?? null];

            return new Response();
        }));
        $before = $_SERVER;

        $harness->request((new ServerRequestFactory())->createServerRequest('PUT', '/notes/5?full=1'));

        self::assertSame(['PUT', '/notes/5?full=1'], $seen);
        self::assertSame($before, $_SERVER);
    }

    public function testRequestHeadersAppearInServer(): void
    {
        $seen = [];
        $harness = new MultiRequestHarness($this->app(function () use (&$seen): ResponseInterface {
            $seen[] = array_intersect_key($_SERVER, array_flip([
                'HTTP_HOST', 'HTTP_ACCEPT', 'HTTP_X_REQUESTED_WITH', 'HTTP_CONTENT_TYPE', 'CONTENT_TYPE',
            ]));

            return new Response();
        }));
        $before = $_SERVER;

        $harness->get('/', null, ['Accept' => 'application/json', 'X-Requested-With' => 'XMLHttpRequest']);
        $harness->post('https://example.test/save', ['title' => 'Hello']);
        $harness->request(
            (new ServerRequestFactory())->createServerRequest('GET', '/')->withAddedHeader('Accept', 'text/html')
                ->withAddedHeader('Accept', 'text/plain')
        );

        self::assertEquals([
            'HTTP_HOST' => 'localhost',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
        ], $seen[0]);
        self::assertEquals([
            'HTTP_HOST' => 'example.test',
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        ], $seen[1]);
        self::assertEquals(['HTTP_ACCEPT' => 'text/html,text/plain'], $seen[2]);
        self::assertSame($before, $_SERVER);
    }

    public function testRequestAndFilesSuperglobalsDescribeTheRequest(): void
    {
        $seen = [];
        $harness = new MultiRequestHarness($this->app(function () use (&$seen): ResponseInterface {
            $seen = ['request' => $_REQUEST, 'files' => $_FILES];

            return new Response();
        }));
        $_REQUEST = ['stale' => '1'];
        $_FILES = ['stale' => ['name' => 'left-over.txt']];
        $before = [$_REQUEST, $_FILES];

        try {
            $harness->post('/save?draft=1&title=from-query', ['title' => 'Hello']);

            self::assertSame(['request' => ['title' => 'Hello', 'draft' => '1'], 'files' => []], $seen);
            self::assertSame($before, [$_REQUEST, $_FILES]);
        } finally {
            $_REQUEST = [];
            $_FILES = [];
        }
    }

    /**
     * get() and post() describe the simulated request only; headers the
     * process's own $_SERVER happens to hold are not part of it.
     */
    public function testRequestHeadersAreNotReadFromTheProcessGlobals(): void
    {
        $seen = [];
        $harness = new MultiRequestHarness($this->app(
            function (ServerRequestInterface $request) use (&$seen): ResponseInterface {
                $seen = [$request->getHeaderLine('Authorization'), $_SERVER['HTTP_AUTHORIZATION'] ?? null];

                return new Response();
            }
        ));
        $before = $_SERVER;
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer left-over';

        try {
            $harness->get('/');
        } finally {
            $_SERVER = $before;
        }

        self::assertSame(['', null], $seen);
    }

    /**
     * Session settings cannot be changed once output has been sent, so the
     * harness has to refuse up front and say where the output came from.
     */
    public function testOutputBeforeARequestIsRefusedWithItsOrigin(): void
    {
        $result = $this->runInChildProcess(<<<'PHP'
            $_SESSION = ['outer' => 1];
            $snapshot = static fn (): array => [
                session_id(), session_status(), $_SESSION ?? null, $_COOKIE, $_GET, $_POST, $_SERVER,
                ini_get('session.use_cookies'), ini_get('session.cache_limiter'), ini_get('session.save_path'),
            ];
            $before = $snapshot();
            $harness = new CrisperCode\Testing\MultiRequestHarness($app);

            echo 'x';
            flush();

            $result = [
                'request' => $attempt(fn () => $harness->get('/?a=1', 'visitor')),
                'read' => $attempt(fn () => $harness->sessionData('visitor')),
            ];
            $result['handled'] = $app->handled;
            $result['unchanged'] = $before === $snapshot();
            PHP);

        self::assertRefusedBecauseOutputStarted($result['request']);
        self::assertRefusedBecauseOutputStarted($result['read']);
        self::assertSame(0, $result['handled']);
        self::assertTrue($result['unchanged']);
    }

    /**
     * PHP could not put the session settings back once output had been sent,
     * so what the app prints is held until they are, and only then passed on.
     */
    public function testOutputDuringARequestIsPassedOnAfterEverythingIsRestored(): void
    {
        $result = $this->runInChildProcess(<<<'PHP'
            $_SESSION = ['outer' => 1];
            $_COOKIE = ['theme' => 'dark'];
            $snapshot = static fn (): array => [
                session_id(), session_status(), $_SESSION ?? null, $_COOKIE, $_GET, $_POST, $_SERVER,
                ini_get('session.use_cookies'), ini_get('session.cache_limiter'), ini_get('session.save_path'),
                ini_get('session.use_strict_mode'), ini_get('session.gc_probability'),
            ];
            $before = $snapshot();
            $app->printAndFail = true;
            $harness = new CrisperCode\Testing\MultiRequestHarness($app);

            $result = [];
            foreach (['first', 'second'] as $name) {
                $result[$name] = $attempt(fn () => $harness->post('/save?a=1', ['title' => 'Hello'], 'visitor'));
                $result[$name . 'Restored'] = $before === $snapshot();
            }
            $result['handled'] = $app->handled;
            PHP);

        self::assertSame(['LogicException', 'app failure'], $result['first']);
        self::assertTrue($result['firstRestored']);
        self::assertSame('x', $result['output']);
        // Nothing buffers the child's output, so by now it has really been
        // sent and the next request cannot run; it says why.
        self::assertRefusedBecauseOutputStarted($result['second']);
        self::assertStringContainsString('printed during an earlier request', $result['second'][1]);
        self::assertTrue($result['secondRestored']);
        self::assertSame(1, $result['handled']);
    }

    public function testOutputFromTheAppReachesTheTestsOwnBuffer(): void
    {
        $before = $this->globalState();
        $harness = new MultiRequestHarness($this->app(function (): ResponseInterface {
            echo 'printed ';
            ob_start();
            echo 'by the app';

            return new Response();
        }));
        $level = ob_get_level();

        $this->expectOutputString('printed by the app');
        $harness->get('/');

        self::assertSame($level, ob_get_level());
        self::assertSame($before, $this->globalState());
    }

    public function testSessionIsOpenDuringTheRequestAndSuperglobalsDescribeIt(): void
    {
        $seen = [];
        $app = $this->app(function () use (&$seen): ResponseInterface {
            $seen = [
                'status' => session_status(),
                'get' => $_GET,
                'post' => $_POST,
                'method' => $_SERVER['REQUEST_METHOD'] ?? null,
                'uri' => $_SERVER['REQUEST_URI'] ?? null,
            ];

            return new Response();
        });
        $harness = new MultiRequestHarness($app);

        $harness->post('/save?draft=1', ['title' => 'Hello']);

        self::assertSame([
            'status' => PHP_SESSION_ACTIVE,
            'get' => ['draft' => '1'],
            'post' => ['title' => 'Hello'],
            'method' => 'POST',
            'uri' => '/save?draft=1',
        ], $seen);
    }

    public function testGlobalStateIsRestoredAfterARequest(): void
    {
        $before = $this->globalState();

        $harness = new MultiRequestHarness($this->counterApp());
        $harness->post('/save?draft=1', ['title' => 'Hello'], 'some-session');
        $harness->get('/');
        $harness->sessionData('some-session');

        self::assertSame($before, $this->globalState());
    }

    public function testGlobalStateIsRestoredWhenTheAppThrows(): void
    {
        $before = $this->globalState();
        $harness = new MultiRequestHarness($this->app(function (): ResponseInterface {
            $_SESSION['kept'] = true;
            throw new RuntimeException('boom');
        }));

        try {
            $harness->get('/', 'failing-session');
            self::fail('The exception from the app should propagate.');
        } catch (RuntimeException $e) {
            self::assertSame('boom', $e->getMessage());
        }

        self::assertSame($before, $this->globalState());
        // As under a worker, the session is still written when the request fails.
        self::assertSame(['kept' => true], $harness->sessionData('failing-session'));
    }

    public function testSessionThatWasAlreadyOpenIsResumed(): void
    {
        session_start();
        // Whatever ID the session got: strict mode, if a previous test left it on, picks its own.
        $outer = session_id();
        $_SESSION = ['outer' => 'value'];

        $harness = new MultiRequestHarness($this->counterApp());
        $harness->get('/', 'inner-session');

        self::assertSame(PHP_SESSION_ACTIVE, session_status());
        self::assertSame($outer, session_id());
        self::assertSame(['outer' => 'value'], $_SESSION);
        self::assertSame(['count' => 1], $harness->sessionData('inner-session'));
    }

    public function testReferenceTheCallerHoldsIntoItsSessionStaysAttached(): void
    {
        $_SESSION = ['token' => 'a'];
        $token = &$_SESSION['token'];

        $harness = new MultiRequestHarness($this->counterApp());
        $harness->get('/');
        $token = 'b';

        self::assertSame(['token' => 'b'], $_SESSION);
    }

    public function testSessionIsUnsetAgainWhenThereWasNone(): void
    {
        unset($_SESSION);

        $harness = new MultiRequestHarness($this->counterApp());
        $harness->get('/');

        self::assertFalse(isset($_SESSION));
    }

    public function testBeforeRequestRunsInsideTheSession(): void
    {
        $calls = [];
        $harness = new MultiRequestHarness(
            $this->counterApp(),
            function (ServerRequestInterface $request) use (&$calls): void {
                $calls[] = [$request->getUri()->getPath(), session_status(), $_SESSION['count'] ?? 0];
            }
        );

        $harness->get('/a', 'hooked');
        $harness->get('/b', 'hooked');

        self::assertSame([['/a', PHP_SESSION_ACTIVE, 0], ['/b', PHP_SESSION_ACTIVE, 1]], $calls);
    }

    public function testSlimAppIsHandledDirectly(): void
    {
        $app = AppFactory::create();
        $app->get('/hello', function (ServerRequestInterface $request, ResponseInterface $response): ResponseInterface {
            $_SESSION['visits'] = ($_SESSION['visits'] ?? 0) + 1;
            $name = $request->getQueryParams()['name'] ?? '';
            $response->getBody()->write($name . ':' . $_SESSION['visits'] . ':' . $request->getHeaderLine('X-Test'));

            return $response;
        });
        $app->post('/echo', function (ServerRequestInterface $request, ResponseInterface $response): ResponseInterface {
            $body = (array) $request->getParsedBody();
            $response->getBody()->write($body['title'] . '|' . $request->getBody());

            return $response->withStatus(201);
        });
        $harness = new MultiRequestHarness($app);

        $harness->get('/hello?name=a', 'slim-session');
        $response = $harness->get('/hello?name=b', 'slim-session', ['X-Test' => 'yes']);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('b:2:yes', (string) $response->getBody());

        $response = $harness->post('/echo', ['title' => 'Hi there'], 'slim-session');
        self::assertSame(201, $response->getStatusCode());
        self::assertSame('Hi there|title=Hi+there', (string) $response->getBody());
    }

    public function testInvalidSessionIdIsRejected(): void
    {
        $harness = new MultiRequestHarness($this->counterApp());

        $this->expectException(InvalidArgumentException::class);
        $harness->get('/', '../escape');
    }

    public function testCloseRemovesStoredSessions(): void
    {
        // The harness's own directory, as the app sees it during a request.
        $directory = '';
        $harness = new MultiRequestHarness($this->counterApp(), function () use (&$directory): void {
            $directory = (string) session_save_path();
        });

        $harness->get('/', 'short-lived');
        $first = $directory;
        self::assertStringContainsString('crispercode-harness-', $first);
        self::assertFileExists($first . '/sess_short-lived');

        $harness->close();

        self::assertDirectoryDoesNotExist($first);
        // Still usable; the earlier session is gone.
        self::assertSame('1', (string) $harness->get('/', 'short-lived')->getBody());
        $second = $directory;
        self::assertDirectoryExists($second);

        $harness->close();

        self::assertDirectoryDoesNotExist($second);
    }

    /**
     * An app that counts the requests each session has made.
     */
    private function counterApp(): RequestHandlerInterface
    {
        return $this->app(function (): ResponseInterface {
            $_SESSION['count'] = ($_SESSION['count'] ?? 0) + 1;
            $response = new Response();
            $response->getBody()->write((string) $_SESSION['count']);

            return $response;
        });
    }

    /**
     * An app that, on its first request, binds itself to one element of
     * $_SESSION and from then on records each request's path through it.
     */
    private function elementReferenceApp(): RequestHandlerInterface
    {
        return new class implements RequestHandlerInterface {
            /** @var array<int, string>|null */
            private ?array $bag = null;

            private bool $bound = false;

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                if (!$this->bound) {
                    $_SESSION['bag'] = [];
                    $this->bag = &$_SESSION['bag'];
                    $this->bound = true;
                }
                $this->bag[] = $request->getUri()->getPath();

                return new Response();
            }
        };
    }

    /**
     * An app that binds itself to the whole of $_SESSION on its first request,
     * stores a value on /store and reports what its reference shows.
     */
    private function wholeSessionReferenceApp(): RequestHandlerInterface
    {
        return new class implements RequestHandlerInterface {
            /** @var array<array-key, mixed>|null */
            private ?array $session = null;

            private bool $bound = false;

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                if (!$this->bound) {
                    $this->session = &$_SESSION;
                    $this->bound = true;
                }
                if ($request->getUri()->getPath() === '/store') {
                    $_SESSION['secret'] = 'from-store';
                }
                $response = new Response();
                $response->getBody()->write((string) json_encode($this->session));

                return $response;
            }
        };
    }

    /**
     * Runs code in a separate PHP process, where output is really sent (this
     * test run must print nothing), with every warning turned into an
     * exception. The code gets `$app`, a handler that counts its calls and,
     * with `printAndFail` set, prints and then throws, and `$attempt`, which
     * runs a call and returns the class and message of what it threw or null;
     * it leaves its findings in `$result`.
     *
     * @return array<string, mixed>
     */
    private function runInChildProcess(string $code): array
    {
        $prelude = <<<'PHP'
            error_reporting(E_ALL);
            set_error_handler(static function (int $level, string $message, string $file, int $line): never {
                throw new ErrorException($message, 0, $level, $file, $line);
            });
            // Runs a call and reports what it threw, if anything.
            $attempt = static function (callable $call): ?array {
                try {
                    $call();

                    return null;
                } catch (Throwable $e) {
                    return [$e::class, $e->getMessage()];
                }
            };
            $app = new class implements Psr\Http\Server\RequestHandlerInterface {
                public int $handled = 0;
                public bool $printAndFail = false;

                public function handle(
                    Psr\Http\Message\ServerRequestInterface $request
                ): Psr\Http\Message\ResponseInterface {
                    $this->handled++;
                    $_SESSION['seen'] = true;
                    if ($this->printAndFail) {
                        echo 'x';
                        flush();
                        throw new LogicException('app failure');
                    }

                    return new Slim\Psr7\Response();
                }
            };
            PHP;
        $script = "<?php\ndeclare(strict_types=1);\n"
            . 'require ' . var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true) . ";\n"
            . $prelude . "\n"
            . $code . "\n"
            . 'file_put_contents("php://stderr", json_encode($result));';

        $process = proc_open(
            [PHP_BINARY],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        self::assertIsResource($process);
        fwrite($pipes[0], $script);
        fclose($pipes[0]);
        $standardOutput = (string) stream_get_contents($pipes[1]);
        $errorOutput = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        $result = json_decode($errorOutput, true);
        self::assertIsArray($result, $errorOutput . $standardOutput);
        $result['output'] = $standardOutput;

        return $result;
    }

    /**
     * @param Closure(ServerRequestInterface): ResponseInterface $handle
     */
    private function app(Closure $handle): RequestHandlerInterface
    {
        return new class ($handle) implements RequestHandlerInterface {
            public function __construct(private readonly Closure $handle)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return ($this->handle)($request);
            }
        };
    }

    private function defineSessionBeforehand(bool $defined): void
    {
        if ($defined) {
            $_SESSION = [];
        } else {
            unset($_SESSION);
        }
    }

    /**
     * @param array{class-string, string}|null $outcome What a call in the child process threw.
     */
    private static function assertRefusedBecauseOutputStarted(?array $outcome): void
    {
        self::assertNotNull($outcome);
        self::assertSame(RuntimeException::class, $outcome[0], $outcome[1]);
        self::assertMatchesRegularExpression('/output had already started at .+:\d+/', $outcome[1]);
    }

    /**
     * @return array<string, mixed>
     */
    private function globalState(): array
    {
        $ini = [];
        foreach (self::INI_KEYS as $key) {
            $ini[$key] = ini_get($key);
        }

        return [
            'ini' => $ini,
            'status' => session_status(),
            'id' => session_id(),
            'session' => $_SESSION ?? null,
            'get' => $_GET,
            'post' => $_POST,
            'cookie' => $_COOKIE,
            'server' => $_SERVER,
            'request' => $_REQUEST,
            'files' => $_FILES,
        ];
    }
}
