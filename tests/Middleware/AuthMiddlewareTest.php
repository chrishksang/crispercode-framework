<?php

declare(strict_types=1);

namespace Tests\CrisperCode\Middleware;

use CrisperCode\Config\FrameworkConfig;
use CrisperCode\Entity\User;
use CrisperCode\Middleware\AuthMiddleware;
use CrisperCode\Service\AuthService;
use CrisperCode\Utils\IpAddressHelper;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UriInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Tests for AuthMiddleware.
 */
class AuthMiddlewareTest extends TestCase
{
    private AuthService&MockObject $authServiceMock;
    private ResponseFactoryInterface&MockObject $responseFactoryMock;
    private ServerRequestInterface&MockObject $requestMock;
    private RequestHandlerInterface&MockObject $handlerMock;
    private IpAddressHelper $ipAddressHelper;

    protected function setUp(): void
    {
        $this->authServiceMock = $this->createMock(AuthService::class);
        $this->responseFactoryMock = $this->createMock(ResponseFactoryInterface::class);
        $this->requestMock = $this->createMock(ServerRequestInterface::class);
        $this->handlerMock = $this->createMock(RequestHandlerInterface::class);
        $this->ipAddressHelper = new IpAddressHelper(new FrameworkConfig(rootPath: '/tmp'));
    }

    public function testRedirectsToLoginWhenNotAuthenticated(): void
    {
        // Arrange
        $this->authServiceMock->method('getUser')->willReturn(null);

        $uriMock = $this->createMock(UriInterface::class);
        $uriMock->method('__toString')->willReturn('/protected-page');
        $this->requestMock->method('getUri')->willReturn($uriMock);

        $responseMock = $this->createMock(ResponseInterface::class);
        $responseMock->method('withHeader')
            ->with('Location', '/login')
            ->willReturnSelf();

        $this->responseFactoryMock->method('createResponse')
            ->with(302)
            ->willReturn($responseMock);

        // Act
        $middleware = new AuthMiddleware($this->authServiceMock, $this->responseFactoryMock, $this->ipAddressHelper);
        $result = $middleware($this->requestMock, $this->handlerMock);

        // Assert
        $this->assertSame($responseMock, $result);
    }

    public function testPassesRequestToHandlerWhenAuthenticated(): void
    {
        // Arrange
        $userMock = $this->createMock(User::class);
        $this->authServiceMock->method('getUser')->willReturn($userMock);

        $modifiedRequest = $this->createMock(ServerRequestInterface::class);
        $this->requestMock->method('withAttribute')
            ->with('user', $userMock)
            ->willReturn($modifiedRequest);

        $expectedResponse = $this->createMock(ResponseInterface::class);
        $this->handlerMock->expects($this->once())
            ->method('handle')
            ->with($modifiedRequest)
            ->willReturn($expectedResponse);

        // Act
        $middleware = new AuthMiddleware($this->authServiceMock, $this->responseFactoryMock, $this->ipAddressHelper);
        $result = $middleware($this->requestMock, $this->handlerMock);

        // Assert
        $this->assertSame($expectedResponse, $result);
    }

    public function testAddsUserToRequestAttributes(): void
    {
        // Arrange
        $userMock = $this->createMock(User::class);
        $this->authServiceMock->method('getUser')->willReturn($userMock);

        $modifiedRequest = $this->createMock(ServerRequestInterface::class);
        $this->requestMock->expects($this->once())
            ->method('withAttribute')
            ->with('user', $userMock)
            ->willReturn($modifiedRequest);

        $expectedResponse = $this->createMock(ResponseInterface::class);
        $this->handlerMock->method('handle')->willReturn($expectedResponse);

        // Act
        $middleware = new AuthMiddleware($this->authServiceMock, $this->responseFactoryMock, $this->ipAddressHelper);
        $middleware($this->requestMock, $this->handlerMock);
    }

    public function testRememberMeLoginIsGivenTheClientIpFromTheHelper(): void
    {
        $this->authServiceMock->method('getUser')->willReturn(null);
        $this->authServiceMock->expects($this->once())
            ->method('attemptRememberMeLogin')
            ->with('TestAgent', '203.0.113.9')
            ->willReturn(false);

        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', '/protected-page', ['REMOTE_ADDR' => '172.18.0.1'])
            ->withHeader('User-Agent', 'TestAgent')
            ->withHeader('Cf-Connecting-Ip', '203.0.113.9');

        $responseMock = $this->createMock(ResponseInterface::class);
        $responseMock->method('withHeader')->willReturnSelf();
        $this->responseFactoryMock->method('createResponse')->willReturn($responseMock);

        $helper = new IpAddressHelper(new FrameworkConfig(
            rootPath: '/tmp',
            trustedProxies: ['172.16.0.0/12'],
            clientIpHeader: 'Cf-Connecting-Ip',
        ));

        $middleware = new AuthMiddleware($this->authServiceMock, $this->responseFactoryMock, $helper);
        $middleware($request, $this->handlerMock);
    }

    public function testStoresIntendedUrlInSession(): void
    {
        // Start session for this test
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }

        // Arrange
        $this->authServiceMock->method('getUser')->willReturn(null);

        $uriMock = $this->createMock(UriInterface::class);
        $uriMock->method('__toString')->willReturn('/dashboard');
        $this->requestMock->method('getUri')->willReturn($uriMock);

        $responseMock = $this->createMock(ResponseInterface::class);
        $responseMock->method('withHeader')->willReturnSelf();

        $this->responseFactoryMock->method('createResponse')
            ->with(302)
            ->willReturn($responseMock);

        // Act
        $middleware = new AuthMiddleware($this->authServiceMock, $this->responseFactoryMock, $this->ipAddressHelper);
        $middleware($this->requestMock, $this->handlerMock);

        // Assert
        $this->assertSame('/dashboard', $_SESSION['intended_url']);

        // Cleanup
        unset($_SESSION['intended_url']);
    }

    public function testDoesNotStoreLoginPathAsIntendedUrl(): void
    {
        // Start session for this test
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }

        // Clear any previous intended_url
        unset($_SESSION['intended_url']);

        // Arrange
        $this->authServiceMock->method('getUser')->willReturn(null);

        $uriMock = $this->createMock(UriInterface::class);
        $uriMock->method('__toString')->willReturn('/login');
        $this->requestMock->method('getUri')->willReturn($uriMock);

        $responseMock = $this->createMock(ResponseInterface::class);
        $responseMock->method('withHeader')->willReturnSelf();

        $this->responseFactoryMock->method('createResponse')
            ->with(302)
            ->willReturn($responseMock);

        // Act
        $middleware = new AuthMiddleware($this->authServiceMock, $this->responseFactoryMock, $this->ipAddressHelper);
        $middleware($this->requestMock, $this->handlerMock);

        // Assert - login path should not be stored as intended URL
        $this->assertArrayNotHasKey('intended_url', $_SESSION);
    }

    public function testASessionEndedForAnUnverifiedEmailIsAnsweredLikeAnAnonymousRequest(): void
    {
        $this->authServiceMock->method('getUser')->willReturn($this->createMock(User::class));
        $this->authServiceMock->expects($this->once())->method('logoutIfEmailUnverified')->willReturn(true);
        $this->authServiceMock->expects($this->never())->method('attemptRememberMeLogin');
        $this->handlerMock->expects($this->never())->method('handle');

        $uriMock = $this->createMock(UriInterface::class);
        $uriMock->method('__toString')->willReturn('/login');
        $this->requestMock->method('getUri')->willReturn($uriMock);

        $responseMock = $this->createMock(ResponseInterface::class);
        $responseMock->expects($this->once())
            ->method('withHeader')
            ->with('Location', '/login')
            ->willReturnSelf();
        $this->responseFactoryMock->method('createResponse')->with(302)->willReturn($responseMock);

        $middleware = new AuthMiddleware($this->authServiceMock, $this->responseFactoryMock, $this->ipAddressHelper);

        $this->assertSame($responseMock, $middleware($this->requestMock, $this->handlerMock));
    }
}
