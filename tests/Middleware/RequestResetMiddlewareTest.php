<?php

declare(strict_types=1);

namespace Tests\CrisperCode\Middleware;

use CrisperCode\Enum\Roles;
use CrisperCode\Middleware\RequestResetMiddleware;
use CrisperCode\Sentry\TracedTwig;
use CrisperCode\Service\AuthService;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;
use Slim\Csrf\Guard;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Slim\Views\Twig;
use Twig\Loader\ArrayLoader;

class RequestResetMiddlewareTest extends TestCase
{
    private AuthService&MockObject $authService;
    private Guard&MockObject $guard;
    private Twig $twig;
    private ServerRequestInterface&MockObject $request;
    private RequestHandlerInterface&MockObject $handler;

    protected function setUp(): void
    {
        $this->authService = $this->createMock(AuthService::class);
        $this->guard = $this->createMock(Guard::class);
        $this->guard->method('getTokenNameKey')->willReturn('csrf_name');
        $this->guard->method('getTokenValueKey')->willReturn('csrf_value');
        $this->twig = new Twig(new ArrayLoader(['page.twig' => 'page']));
        $this->request = $this->createMock(ServerRequestInterface::class);
        $this->handler = $this->createMock(RequestHandlerInterface::class);
    }

    public function testResetsStateThenDelegatesToTheHandler(): void
    {
        $calls = [];
        $response = $this->createMock(ResponseInterface::class);

        $this->authService->expects($this->once())
            ->method('resetState')
            ->willReturnCallback(function () use (&$calls): void {
                $calls[] = 'resetState';
            });
        // No argument: that is what makes the guard bind to the live $_SESSION.
        $this->guard->expects($this->once())
            ->method('setStorage')
            ->with(null)
            ->willReturnCallback(function () use (&$calls): Guard {
                $calls[] = 'setStorage';

                return $this->guard;
            });
        $this->handler->expects($this->once())
            ->method('handle')
            ->with($this->request)
            ->willReturnCallback(function () use (&$calls, $response): ResponseInterface {
                $calls[] = 'handle';

                return $response;
            });

        $middleware = new RequestResetMiddleware($this->authService, $this->guard, $this->twig);

        self::assertSame($response, $middleware($this->request, $this->handler));
        self::assertSame(['resetState', 'setStorage', 'handle'], $calls);
        self::assertArrayHasKey('csrf', $this->twig->getEnvironment()->getGlobals());
    }

    public function testFailureToBindTheGuardToASessionPropagates(): void
    {
        $failure = new RuntimeException('Invalid CSRF storage.');
        $this->guard->method('setStorage')->willThrowException($failure);
        $this->handler->expects($this->never())->method('handle');

        $middleware = new RequestResetMiddleware($this->authService, $this->guard, $this->twig);

        try {
            $middleware($this->request, $this->handler);
            self::fail('The exception was swallowed.');
        } catch (RuntimeException $caught) {
            self::assertSame($failure, $caught);
        }
    }

    public function testRegistersTheCsrfGlobalWithTheGuardsFieldNames(): void
    {
        $guard = $this->createMock(Guard::class);
        $guard->method('getTokenNameKey')->willReturn('token_name');
        $guard->method('getTokenValueKey')->willReturn('token_value');
        $this->handler->method('handle')->willReturn($this->createMock(ResponseInterface::class));

        (new RequestResetMiddleware($this->authService, $guard, $this->twig))($this->request, $this->handler);

        self::assertSame(
            [
                'keys' => ['name' => 'token_name', 'value' => 'token_value'],
                'name' => null,
                'value' => null,
            ],
            $this->twig->getEnvironment()->getGlobals()['csrf'] ?? null
        );
    }

    public function testResetsGlobalsToTheirDefaultsOnEveryRequest(): void
    {
        $environment = $this->twig->getEnvironment();
        // Values may be anything Twig accepts, not only scalars.
        $defaults = ['is_admin' => false, 'role' => Roles::USER, 'current_path' => '/'];
        $middleware = new RequestResetMiddleware($this->authService, $this->guard, $this->twig, $defaults);
        $csrfDefault = [
            'keys' => ['name' => 'csrf_name', 'value' => 'csrf_value'],
            'name' => null,
            'value' => null,
        ];
        // What the rest of a request does: set the globals, then render.
        $this->handler->method('handle')->willReturnCallback(function () use ($environment): ResponseInterface {
            $environment->addGlobal('csrf', ['keys' => [], 'name' => 'csrf123', 'value' => 'secret']);
            $environment->addGlobal('is_admin', true);
            $environment->addGlobal('role', Roles::ADMIN);
            $environment->addGlobal('current_path', '/admin');

            return $this->twig->render(new Response(), 'page.twig');
        });

        $middleware($this->request, $this->handler);
        self::assertTrue($environment->getGlobals()['is_admin']);

        // The next request stops before anything sets them again.
        $middleware($this->request, $this->createMock(RequestHandlerInterface::class));

        $globals = $environment->getGlobals();
        self::assertSame($csrfDefault, $globals['csrf']);
        self::assertFalse($globals['is_admin']);
        self::assertSame(Roles::USER, $globals['role']);
        self::assertSame('/', $globals['current_path']);
    }

    public function testGlobalsAreAtTheirDefaultsBeforeTheGuardIsBound(): void
    {
        $environment = $this->twig->getEnvironment();
        $middleware = new RequestResetMiddleware($this->authService, $this->guard, $this->twig, ['is_admin' => false]);
        $middleware($this->request, $this->handler);
        $environment->addGlobal('csrf', ['keys' => [], 'name' => 'csrf123', 'value' => 'secret']);
        $environment->addGlobal('is_admin', true);

        // Binding the guard can throw, and the error page is rendered from whatever the globals are then.
        $seen = null;
        $guard = $this->createMock(Guard::class);
        $guard->method('getTokenNameKey')->willReturn('csrf_name');
        $guard->method('getTokenValueKey')->willReturn('csrf_value');
        $guard->method('setStorage')->willReturnCallback(function () use (&$seen, $environment): never {
            $seen = $environment->getGlobals();

            throw new RuntimeException('Invalid CSRF storage.');
        });
        $middleware = new RequestResetMiddleware($this->authService, $guard, $this->twig, ['is_admin' => false]);

        try {
            $middleware($this->request, $this->handler);
            self::fail('The exception was swallowed.');
        } catch (RuntimeException) {
            self::assertIsArray($seen);
            self::assertSame(
                ['keys' => ['name' => 'csrf_name', 'value' => 'csrf_value'], 'name' => null, 'value' => null],
                $seen['csrf'] ?? null
            );
            self::assertFalse($seen['is_admin'] ?? null);
        }
    }

    public function testFirstRequestRegistersGlobalsSoLaterUpdatesAreAllowedAfterARender(): void
    {
        $environment = $this->twig->getEnvironment();
        $middleware = new RequestResetMiddleware($this->authService, $this->guard, $this->twig, ['is_admin' => false]);
        $this->handler->method('handle')->willReturnCallback(
            fn (): ResponseInterface => $this->twig->render(new Response(), 'page.twig')
        );

        $middleware($this->request, $this->handler);
        // Twig is initialised now and would refuse a global it has not seen.
        $environment->addGlobal('is_admin', true);
        $environment->addGlobal('csrf', ['keys' => [], 'name' => 'csrf123', 'value' => 'secret']);

        self::assertTrue($environment->getGlobals()['is_admin']);
        self::assertSame('csrf123', $environment->getGlobals()['csrf']['name']);
    }

    public function testGlobalThatTwigRefusesIsReportedByNameWithTheCause(): void
    {
        // Rendered before the middleware ever ran: Twig takes no new globals from here on.
        $this->twig->render(new Response(), 'page.twig');
        $this->handler->expects($this->never())->method('handle');
        $this->guard->expects($this->never())->method('setStorage');
        $middleware = new RequestResetMiddleware($this->authService, $this->guard, $this->twig, ['is_admin' => false]);

        try {
            $middleware($this->request, $this->handler);
            self::fail('No exception was thrown.');
        } catch (LogicException $caught) {
            // csrf comes first; this view was not built by TwigFactory, so it has none either.
            self::assertStringContainsString('"csrf"', $caught->getMessage());
            self::assertStringContainsString('before RequestResetMiddleware first ran', $caught->getMessage());
            self::assertInstanceOf(LogicException::class, $caught->getPrevious());
            self::assertStringContainsString('Unable to add global "csrf"', $caught->getPrevious()->getMessage());
        }
    }

    public function testRunningAfterTheGuardIsRefused(): void
    {
        // A real guard that runs first and hands the request on, as when the two are added the wrong way round.
        $storage = [];
        $guard = new Guard(new ResponseFactory(), 'csrf', $storage);
        $middleware = new RequestResetMiddleware($this->authService, $guard, $this->twig, ['is_admin' => false]);
        $this->twig->getEnvironment()->addGlobal('is_admin', true);
        $this->authService->expects($this->never())->method('resetState');
        $this->handler->expects($this->never())->method('handle');
        $afterGuard = new class ($middleware, $this->handler) implements RequestHandlerInterface {
            public function __construct(
                private readonly RequestResetMiddleware $middleware,
                private readonly RequestHandlerInterface $next,
            ) {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return ($this->middleware)($request, $this->next);
            }
        };

        try {
            $guard->process((new ServerRequestFactory())->createServerRequest('GET', '/form'), $afterGuard);
            self::fail('No exception was thrown.');
        } catch (LogicException $caught) {
            self::assertStringContainsString('after Slim\\Csrf\\Guard', $caught->getMessage());
            self::assertStringContainsString('$app->add(RequestResetMiddleware::class)', $caught->getMessage());
            // The error page is rendered next and must not show the previous request.
            self::assertFalse($this->twig->getEnvironment()->getGlobals()['is_admin']);
        }
    }

    public function testRejectsAnAppDefaultForTheCsrfGlobal(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('csrf');

        new RequestResetMiddleware($this->authService, $this->guard, $this->twig, ['csrf' => []]);
    }

    public function testRejectsAnAppDefaultForTheCspNonceGlobal(): void
    {
        // It would be set after ContentSecurityPolicyMiddleware, over the nonce the header carries.
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('csp_nonce');

        new RequestResetMiddleware($this->authService, $this->guard, $this->twig, ['csp_nonce' => '']);
    }

    public function testRejectsDefaultsThatAreNotKeyedByGlobalName(): void
    {
        $this->expectException(InvalidArgumentException::class);

        // @phpstan-ignore argument.type (a list of names is the mistake under test)
        new RequestResetMiddleware($this->authService, $this->guard, $this->twig, ['is_admin', 'signed_in']);
    }

    public function testWorksWithATwigSubclass(): void
    {
        $traced = new TracedTwig($this->twig);
        $this->handler->method('handle')->willReturn($this->createMock(ResponseInterface::class));

        (new RequestResetMiddleware($this->authService, $this->guard, $traced, ['is_admin' => false]))(
            $this->request,
            $this->handler
        );

        self::assertFalse($traced->getEnvironment()->getGlobals()['is_admin'] ?? null);
        self::assertArrayHasKey('csrf', $traced->getEnvironment()->getGlobals());
    }

    public function testRebindsARealGuardToTheLiveSession(): void
    {
        $sessionWasActive = session_status() === PHP_SESSION_ACTIVE;
        $hadSession = isset($_SESSION);
        $originalSession = $_SESSION ?? [];
        $originalSessionId = (string) session_id();
        if (!$sessionWasActive) {
            session_start();
        }

        try {
            $_SESSION = [];
            $staleStorage = ['csrf_stale' => 'left over from an earlier request'];
            $guard = new Guard($this->createMock(ResponseFactoryInterface::class), 'csrf', $staleStorage);
            $guard->setPersistentTokenMode(true);
            $this->handler->method('handle')->willReturn($this->createMock(ResponseInterface::class));

            (new RequestResetMiddleware($this->authService, $guard, $this->twig))($this->request, $this->handler);
            $token = $guard->generateToken();

            self::assertSame([$token['csrf_name']], array_keys($_SESSION['csrf'] ?? []));
            self::assertFalse($guard->validateToken('csrf_stale', 'left over from an earlier request'));
        } finally {
            if (!$sessionWasActive) {
                // Destroyed, not aborted: starting the session created its file in session.save_path.
                session_destroy();
                session_id($originalSessionId);
            }
            // Dropped first so the guard's reference into the test's data is not written through.
            unset($_SESSION);
            if ($hadSession) {
                $_SESSION = $originalSession;
            }
        }
    }
}
