<?php

declare(strict_types=1);

namespace Tests\CrisperCode\Testing;

use CrisperCode\Testing\MultiRequestHarness;
use InvalidArgumentException;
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

    protected function setUp(): void
    {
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
        $_SESSION = [];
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
     * keeps a reference into $_SESSION is cut off from later sessions.
     */
    public function testReferenceTakenInOneRequestIsDetachedFromLaterSessions(): void
    {
        $app = new class implements RequestHandlerInterface {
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
        $harness = new MultiRequestHarness($app);
        $alice = $harness->newSessionId();
        $bob = $harness->newSessionId();

        $harness->get('/one', $alice);
        $harness->get('/two', $bob);
        $harness->get('/three', $alice);

        self::assertSame(['bag' => ['/one']], $harness->sessionData($alice));
        self::assertSame([], $harness->sessionData($bob));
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

        self::assertSame(PHP_SESSION_ACTIVE, $seen['status']);
        self::assertSame(['draft' => '1'], $seen['get']);
        self::assertSame(['title' => 'Hello'], $seen['post']);
        self::assertSame('POST', $seen['method']);
        self::assertSame('/save?draft=1', $seen['uri']);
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

    public function testSessionIsUnsetAgainWhenThereWasNone(): void
    {
        unset($_SESSION);

        $harness = new MultiRequestHarness($this->counterApp());
        $harness->get('/');

        self::assertFalse(isset($_SESSION));
    }

    public function testRegeneratedSessionIdIsReported(): void
    {
        $harness = new MultiRequestHarness($this->app(function (): ResponseInterface {
            $_SESSION['user'] = 7;
            session_regenerate_id(true);

            return new Response();
        }));

        $harness->get('/', 'before-login');
        $after = $harness->lastSessionId();

        self::assertNotNull($after);
        self::assertNotSame('before-login', $after);
        self::assertSame(['user' => 7], $harness->sessionData($after));
        self::assertSame([], $harness->sessionData('before-login'));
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
        $leftovers = fn (): array => glob(sys_get_temp_dir() . '/crispercode-harness-*') ?: [];
        $before = $leftovers();
        $harness = new MultiRequestHarness($this->counterApp());
        $harness->get('/', 'short-lived');
        self::assertCount(count($before) + 1, $leftovers());

        $harness->close();

        self::assertSame($before, $leftovers());
        // Still usable; the earlier session is gone.
        self::assertSame('1', (string) $harness->get('/', 'short-lived')->getBody());
        $harness->close();
        self::assertSame($before, $leftovers());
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
     * @param callable(ServerRequestInterface): ResponseInterface $handle
     */
    private function app(callable $handle): RequestHandlerInterface
    {
        return new class ($handle) implements RequestHandlerInterface {
            /** @var callable(ServerRequestInterface): ResponseInterface */
            private $handle;

            /**
             * @param callable(ServerRequestInterface): ResponseInterface $handle
             */
            public function __construct(callable $handle)
            {
                $this->handle = $handle;
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return ($this->handle)($request);
            }
        };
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
        ];
    }
}
