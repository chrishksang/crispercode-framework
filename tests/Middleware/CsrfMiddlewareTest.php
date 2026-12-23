<?php

namespace Tests\CrisperCode\Middleware;

use CrisperCode\Middleware\CsrfMiddleware;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Slim\Csrf\Guard;
use Slim\Psr7\Response;
use Slim\Views\Twig;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

class CsrfMiddlewareTest extends TestCase
{
    private $twigMock;
    private $guardMock;
    private $environmentMock;

    public function setUp(): void
    {
        $this->twigMock = $this->createMock(Twig::class);
        $this->guardMock = $this->createMock(Guard::class);
        $this->environmentMock = $this->createMock(Environment::class);

        $this->twigMock->method('getEnvironment')->willReturn($this->environmentMock);
    }

    public function testCsrfTokensAreRetrievedFromRequestAttributes(): void
    {
        // Arrange
        $nameKey = 'csrf_name';
        $valueKey = 'csrf_value';
        $tokenName = 'test_token_name';
        $tokenValue = 'test_token_value';

        $this->guardMock->method('getTokenNameKey')->willReturn($nameKey);
        $this->guardMock->method('getTokenValueKey')->willReturn($valueKey);

        $request = $this->createMock(ServerRequestInterface::class);
        $request->method('getAttribute')
            ->willReturnMap([
                [$nameKey, null, $tokenName],
                [$valueKey, null, $tokenValue],
            ]);

        $response = $this->createMock(ResponseInterface::class);
        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->method('handle')->willReturn($response);

        // Expect the Twig environment to have addGlobal called with the correct CSRF data
        $this->environmentMock->expects($this->once())
            ->method('addGlobal')
            ->with('csrf', [
                'keys' => [
                    'name' => $nameKey,
                    'value' => $valueKey,
                ],
                'name' => $tokenName,
                'value' => $tokenValue,
            ]);

        // Act
        $middleware = new CsrfMiddleware($this->twigMock, $this->guardMock);
        $result = $middleware($request, $handler);

        // Assert
        $this->assertSame($response, $result);
    }

    public function testMiddlewarePassesRequestToNextHandler(): void
    {
        // Arrange
        $this->guardMock->method('getTokenNameKey')->willReturn('csrf_name');
        $this->guardMock->method('getTokenValueKey')->willReturn('csrf_value');

        $request = $this->createMock(ServerRequestInterface::class);
        $request->method('getAttribute')->willReturn(null);

        $response = $this->createMock(ResponseInterface::class);

        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->expects($this->once())
            ->method('handle')
            ->with($request)
            ->willReturn($response);

        // Act
        $middleware = new CsrfMiddleware($this->twigMock, $this->guardMock);
        $result = $middleware($request, $handler);

        // Assert
        $this->assertSame($response, $result);
    }

    public function testFailureToSetTheGlobalIsLoggedAsAnErrorAndTheRequestContinues(): void
    {
        // A view that has rendered without ever being given a csrf global: Twig refuses to add one now.
        $twig = new Twig(new ArrayLoader(['page.twig' => 'page']));
        $twig->render(new Response(), 'page.twig');

        $this->guardMock->method('getTokenNameKey')->willReturn('csrf_name');
        $this->guardMock->method('getTokenValueKey')->willReturn('csrf_value');
        $request = $this->createMock(ServerRequestInterface::class);
        $request->method('getAttribute')->willReturn('token');
        $response = $this->createMock(ResponseInterface::class);
        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->expects($this->once())->method('handle')->with($request)->willReturn($response);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('debug');
        $logger->expects($this->once())
            ->method('error')
            ->with(
                $this->logicalAnd(
                    $this->stringContains('csrf Twig global could not be set'),
                    $this->stringContains('RequestResetMiddleware'),
                    $this->stringContains('without their CSRF fields')
                ),
                $this->callback(
                    static fn (array $context): bool => ($context['exception'] ?? null) instanceof \LogicException
                )
            );

        $middleware = new CsrfMiddleware($twig, $this->guardMock, $logger);

        $this->assertSame($response, $middleware($request, $handler));
    }

    public function testFailureToSetTheGlobalIsReportedWithoutALoggerAndTheRequestContinues(): void
    {
        $twig = new Twig(new ArrayLoader(['page.twig' => 'page']));
        $twig->render(new Response(), 'page.twig');
        $this->guardMock->method('getTokenNameKey')->willReturn('csrf_name');
        $this->guardMock->method('getTokenValueKey')->willReturn('csrf_value');
        $request = $this->createMock(ServerRequestInterface::class);
        $response = $this->createMock(ResponseInterface::class);
        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->expects($this->once())->method('handle')->with($request)->willReturn($response);

        $middleware = new CsrfMiddleware($twig, $this->guardMock);

        // Without a logger the report goes to PHP's error log; send that to a file for the test.
        $errorLog = (string) tempnam(sys_get_temp_dir(), 'csrf-middleware-test-');
        $previous = ini_set('error_log', $errorLog);
        try {
            $result = $middleware($request, $handler);
            $logged = (string) file_get_contents($errorLog);
        } finally {
            ini_set('error_log', (string) $previous);
            unlink($errorLog);
        }

        $this->assertSame($response, $result);
        $this->assertStringContainsString('csrf Twig global could not be set', $logged);
        $this->assertStringContainsString('RequestResetMiddleware', $logged);
    }
}
