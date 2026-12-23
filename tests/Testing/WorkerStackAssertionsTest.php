<?php

declare(strict_types=1);

namespace Tests\CrisperCode\Testing;

use Closure;
use CrisperCode\Middleware\RequestResetMiddleware;
use CrisperCode\Testing\WorkerStackAssertionFailed;
use CrisperCode\Testing\WorkerStackAssertions;
use DI\Container;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use ReflectionProperty;
use Slim\App;
use Slim\Psr7\Response;
use Slim\Views\Twig;
use Tests\CrisperCode\Fixtures\WorkerModeApp;
use Twig\Environment;

class WorkerStackAssertionsTest extends TestCase
{
    private const array CHECKS = [
        'assertFormsWorkAfterFailurePageFirst',
        'assertTokensAreBoundToTheirSession',
        'assertFailurePageDoesNotLeakTokens',
        'assertAll',
    ];

    private string $errorLog;
    private string $previousErrorLog;

    protected function setUp(): void
    {
        // A mis-wired fixture makes CsrfMiddleware report to PHP's error log, which would otherwise be stderr.
        $this->errorLog = (string) tempnam(sys_get_temp_dir(), 'worker-stack-test-');
        $this->previousErrorLog = (string) ini_set('error_log', $this->errorLog);
    }

    protected function tearDown(): void
    {
        ini_set('error_log', $this->previousErrorLog);
        unlink($this->errorLog);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function checks(): array
    {
        return array_combine(self::CHECKS, array_map(static fn (string $check): array => [$check], self::CHECKS));
    }

    #[DataProvider('checks')]
    public function testEveryCheckPassesOnACorrectlyWiredApp(string $check): void
    {
        $this->expectNotToPerformAssertions();

        self::wired()->$check();
    }

    public function testEachCheckBuildsItsOwnApp(): void
    {
        $built = 0;
        $checks = new WorkerStackAssertions(
            function () use (&$built): App {
                $built++;

                return WorkerModeApp::create();
            },
            '/form',
            '/submit'
        );

        $checks->assertAll();

        self::assertSame(3, $built);
    }

    public function testTokenAcceptedInAnotherSessionIsReportedWithoutTheResetMiddleware(): void
    {
        $message = self::failureOf(self::withoutReset(), 'assertTokensAreBoundToTheirSession');

        self::assertStringContainsString('"tokens are bound to their session"', $message);
        self::assertStringContainsString('POST /submit in a second session', $message);
        self::assertStringContainsString('answered HTTP 200', $message);
        self::assertStringContainsString('expected a CSRF rejection', $message);
        self::assertStringContainsString('$app->add(RequestResetMiddleware::class) straight after', $message);
        self::assertStringContainsString('"Running under a long-running worker"', $message);
    }

    public function testLeakedTokenIsReportedWithoutTheResetMiddleware(): void
    {
        $message = self::failureOf(self::withoutReset(), 'assertFailurePageDoesNotLeakTokens');

        self::assertStringContainsString('"failure page does not leak tokens"', $message);
        self::assertStringContainsString('POST /submit in a second session', $message);
        self::assertStringContainsString('answered HTTP 400', $message);
        self::assertStringContainsString("a page without the first session's token", $message);
        self::assertStringContainsString('csrf Twig global of an earlier request', $message);
        self::assertStringContainsString('RequestResetMiddleware', $message);
    }

    public function testRunningAllChecksReportsAnAppWithoutTheResetMiddleware(): void
    {
        self::assertStringContainsString('RequestResetMiddleware', self::failureOf(self::withoutReset(), 'assertAll'));
    }

    public function testFormWithoutCsrfFieldsAfterAFailurePageIsReported(): void
    {
        // The unchanged app: no reset middleware, and a worker loop that empties Twig's globals.
        $checks = new WorkerStackAssertions(
            static fn (): App => WorkerModeApp::create(requestReset: false),
            '/form',
            '/submit',
            beforeRequest: static function (App $app): void {
                $globals = new ReflectionProperty(Environment::class, 'globals');
                $globals->setValue($app->getContainer()?->get(Twig::class)->getEnvironment(), []);
            }
        );

        $message = self::failureOf($checks, 'assertFormsWorkAfterFailurePageFirst');

        self::assertStringContainsString('"forms work after a failure page is rendered first"', $message);
        self::assertStringContainsString('GET /form in a new session, after a rejected POST', $message);
        self::assertStringContainsString('answered HTTP 200', $message);
        self::assertStringContainsString('non-empty "csrf_name" and "csrf_value" hidden inputs', $message);
        self::assertStringContainsString('RequestResetMiddleware', $message);
        self::assertStringContainsString("empties Twig's globals", $message);
    }

    public function testAppThatFailsEveryRequestAfterAnEarlyRenderIsReported(): void
    {
        $checks = new WorkerStackAssertions(
            static function (): App {
                $app = WorkerModeApp::create();
                $app->getContainer()?->get(Twig::class)->render(new Response(), 'form.twig');

                return $app;
            },
            '/form',
            '/submit'
        );

        $message = self::failureOf($checks, 'assertFormsWorkAfterFailurePageFirst');

        self::assertStringContainsString('POST /submit with no token, as the first request', $message);
        self::assertStringContainsString('answered HTTP 500', $message);
        self::assertStringContainsString('expected a CSRF rejection', $message);
        self::assertStringContainsString('rendered before RequestResetMiddleware first ran', $message);
        self::assertStringContainsString('"Twig globals"', $message);
    }

    public function testExceptionEscapingTheAppIsReportedAsAResetOutsideTheErrorMiddleware(): void
    {
        $checks = new WorkerStackAssertions(
            static function (): App {
                $app = WorkerModeApp::create(requestReset: false);
                // Added last, so outside ErrorMiddleware: what it throws is not turned into an error page.
                $app->add(RequestResetMiddleware::class);
                $app->getContainer()?->get(Twig::class)->render(new Response(), 'form.twig');

                return $app;
            },
            '/form',
            '/submit'
        );

        foreach (self::CHECKS as $check) {
            $failure = self::catchFailure($checks, $check);
            $message = $failure->getMessage();

            self::assertInstanceOf(LogicException::class, $failure->getPrevious());
            self::assertStringContainsString('threw LogicException', $message);
            self::assertStringContainsString('instead of returning a response', $message);
            self::assertStringContainsString('$app->add(ErrorMiddleware::class) must come last', $message);
        }
    }

    public function testCallerSaysWhatARejectionLooksLike(): void
    {
        // Nothing this app returns is a 403, so the token-less POST looks accepted.
        $checks = new WorkerStackAssertions(
            static fn (): App => WorkerModeApp::create(),
            '/form',
            '/submit',
            static fn (ResponseInterface $response): bool => $response->getStatusCode() === 403
        );

        $message = self::failureOf($checks, 'assertFormsWorkAfterFailurePageFirst');

        self::assertStringContainsString('answered HTTP 400', $message);
        self::assertStringContainsString('$isCsrfRejection', $message);
    }

    public function testHeadersAndTheWorkerLoopHookReachEveryRequest(): void
    {
        $seen = [];
        $checks = new WorkerStackAssertions(
            static fn (): App => WorkerModeApp::create(),
            '/form',
            '/submit',
            beforeRequest: static function (App $app, ServerRequestInterface $request) use (&$seen): void {
                $seen[] = $request->getMethod() . ' ' . $request->getHeaderLine('X-Probe');
            },
            headers: ['X-Probe' => 'yes']
        );

        $checks->assertTokensAreBoundToTheirSession();

        self::assertSame(['GET yes', 'POST yes', 'POST yes', 'POST yes'], $seen);
    }

    public function testPageWithoutAFormIsReported(): void
    {
        $checks = new WorkerStackAssertions(static fn (): App => WorkerModeApp::create(), '/health', '/submit');

        $message = self::failureOf($checks, 'assertTokensAreBoundToTheirSession');

        self::assertStringContainsString('GET /health in a new session', $message);
        self::assertStringContainsString('non-empty "csrf_name" and "csrf_value" hidden inputs', $message);
        self::assertStringContainsString('$formUri', $message);
    }

    public function testSessionsAreDeletedAndGlobalStateIsRestoredWhenACheckFails(): void
    {
        $state = self::globalState();

        // Both stay referenced, so the session directory is not removed merely by something being destructed.
        $checks = self::withoutReset();
        $failure = self::catchFailure($checks, 'assertAll');

        self::assertSame($state, self::globalState());
        self::assertInstanceOf(WorkerStackAssertions::class, $checks);
        self::assertNotSame('', $failure->getMessage());
    }

    public function testGlobalStateIsRestoredAndNothingIsPrintedWhenChecksPass(): void
    {
        $state = self::globalState();

        self::wired()->assertAll();

        self::assertSame($state, self::globalState());
        $this->expectOutputString('');
    }

    private static function wired(): WorkerStackAssertions
    {
        return new WorkerStackAssertions(static fn (): App => WorkerModeApp::create(), '/form', '/submit');
    }

    private static function withoutReset(): WorkerStackAssertions
    {
        return new WorkerStackAssertions(
            static fn (): App => WorkerModeApp::create(requestReset: false),
            '/form',
            '/submit'
        );
    }

    private static function failureOf(WorkerStackAssertions $checks, string $check): string
    {
        return self::catchFailure($checks, $check)->getMessage();
    }

    private static function catchFailure(WorkerStackAssertions $checks, string $check): WorkerStackAssertionFailed
    {
        try {
            $checks->$check();
        } catch (WorkerStackAssertionFailed $failure) {
            return $failure;
        }

        self::fail($check . '() did not report the mis-wired app.');
    }

    /**
     * @return array<string, mixed>
     */
    private static function globalState(): array
    {
        return [
            'harness directories' => glob(sys_get_temp_dir() . '/crispercode-harness-*'),
            'session status' => session_status(),
            'session id' => session_id(),
            'session' => $_SESSION ?? null,
            'save path' => ini_get('session.save_path'),
            'strict mode' => ini_get('session.use_strict_mode'),
            'use cookies' => ini_get('session.use_cookies'),
            'superglobals' => [$_GET, $_POST, $_COOKIE, $_SERVER],
        ];
    }
}
