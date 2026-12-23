<?php

declare(strict_types=1);

namespace Tests\CrisperCode\Middleware;

use CrisperCode\Middleware\RequestResetMiddleware;
use CrisperCode\Service\AuthService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;
use Slim\Csrf\Guard;

class RequestResetMiddlewareTest extends TestCase
{
    private AuthService&MockObject $authService;
    private Guard&MockObject $guard;
    private ServerRequestInterface&MockObject $request;
    private RequestHandlerInterface&MockObject $handler;

    protected function setUp(): void
    {
        $this->authService = $this->createMock(AuthService::class);
        $this->guard = $this->createMock(Guard::class);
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

        $middleware = new RequestResetMiddleware($this->authService, $this->guard);

        self::assertSame($response, $middleware($this->request, $this->handler));
        self::assertSame(['resetState', 'setStorage', 'handle'], $calls);
    }

    public function testFailureToBindTheGuardToASessionPropagates(): void
    {
        $failure = new RuntimeException('Invalid CSRF storage.');
        $this->guard->method('setStorage')->willThrowException($failure);
        $this->handler->expects($this->never())->method('handle');

        $middleware = new RequestResetMiddleware($this->authService, $this->guard);

        try {
            $middleware($this->request, $this->handler);
            self::fail('The exception was swallowed.');
        } catch (RuntimeException $caught) {
            self::assertSame($failure, $caught);
        }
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

            (new RequestResetMiddleware($this->authService, $guard))($this->request, $this->handler);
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
