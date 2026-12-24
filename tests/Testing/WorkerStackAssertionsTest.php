<?php

declare(strict_types=1);

namespace Tests\CrisperCode\Testing;

use Closure;
use CrisperCode\Config\FrameworkConfig;
use CrisperCode\Middleware\CsrfMiddleware;
use CrisperCode\Middleware\RequestResetMiddleware;
use CrisperCode\Testing\WorkerStackAssertionFailed;
use CrisperCode\Testing\WorkerStackAssertions;
use DI\Container;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use ReflectionProperty;
use RuntimeException;
use Slim\App;
use Slim\Csrf\Guard;
use Slim\Factory\AppFactory;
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
        'assertResetRunsInsideErrorMiddleware',
        'assertAll',
    ];

    private const string RESET_CHECK = 'assertResetRunsInsideErrorMiddleware';

    /**
     * @return array<string, array{string}>
     */
    public static function checks(): array
    {
        return array_combine(self::CHECKS, array_map(static fn (string $check): array => [$check], self::CHECKS));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function checksThatPost(): array
    {
        return array_diff_key(self::checks(), [self::RESET_CHECK => null]);
    }

    #[DataProvider('checks')]
    public function testEveryCheckPassesOnACorrectlyWiredApp(string $check): void
    {
        $this->expectNotToPerformAssertions();

        self::wired()->$check();
    }

    public function testEveryRequestSequenceStartsOnAnAppOfItsOwn(): void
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

        // One per check, and one more on which the first check looks at the form before any failure page.
        self::assertSame(5, $built);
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

    public function testFormThatFailsAfterAFailurePageIsReported(): void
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
        self::assertStringContainsString('answered HTTP 500', $message);
        self::assertStringContainsString('expected the page with the form (HTTP 200)', $message);
        self::assertStringContainsString('RequestResetMiddleware', $message);
        self::assertStringContainsString("empties Twig's globals", $message);
        self::assertStringContainsString('On an app that had served nothing this page was answered', $message);
        self::assertStringContainsString('CsrfMiddleware', $message);
        self::assertStringNotContainsString('$formUri', $message);
    }

    public function testFormWithoutCsrfFieldsAfterAFailurePageIsReported(): void
    {
        // An app with a csrf middleware of its own that carries on when Twig refuses the global.
        $checks = new WorkerStackAssertions(
            static function (): App {
                $app = WorkerModeApp::create(requestReset: false);
                $container = self::container($app);
                // As a value: PHP-DI would take a bare closure for the entry's factory.
                $container->set(CsrfMiddleware::class, \DI\value(static function (
                    ServerRequestInterface $request,
                    RequestHandlerInterface $handler
                ) use ($container): ResponseInterface {
                    $guard = $container->get(Guard::class);
                    try {
                        $container->get(Twig::class)->getEnvironment()->addGlobal('csrf', [
                            'keys' => ['name' => $guard->getTokenNameKey(), 'value' => $guard->getTokenValueKey()],
                            'name' => $request->getAttribute($guard->getTokenNameKey()),
                            'value' => $request->getAttribute($guard->getTokenValueKey()),
                        ]);
                    } catch (LogicException) {
                    }

                    return $handler->handle($request);
                }));

                return $app;
            },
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
        self::assertStringContainsString('On an app that had served nothing this page had them', $message);
        self::assertStringNotContainsString('$formUri', $message);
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

        self::assertStringContainsString('GET /form as the first request', $message);
        self::assertStringContainsString('answered HTTP 500', $message);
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

        self::assertStringContainsString('POST /submit with no token, as the first request', $message);
        self::assertStringContainsString('answered HTTP 400;', $message);
        self::assertStringContainsString('expected a CSRF rejection, as $isCsrfRejection describes it', $message);
        self::assertStringContainsString('getStatusCode() === 400', $message);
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

        self::assertSame(['GET yes', 'POST yes', 'POST yes', 'POST yes', 'POST yes'], $seen);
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

    /**
     * @return array<string, array{string, string}>
     */
    public static function wrongFormUris(): array
    {
        return [
            'not found' => ['/nowhere', 'answered HTTP 404;'],
            'redirect to a login page' => ['/account', 'answered HTTP 302 (Location: /login);'],
            'page without a form' => ['/health', 'answered HTTP 200;'],
        ];
    }

    #[DataProvider('wrongFormUris')]
    public function testWrongFormUriIsReportedAsSuchByEveryCheck(string $formUri, string $answer): void
    {
        foreach (self::CHECKS as $check) {
            $message = self::failureOf(self::checksOn(self::extraRoutes(...), $formUri), $check);

            self::assertStringContainsString('GET ' . $formUri, $message, $check);
            self::assertStringContainsString($answer, $message, $check);
            self::assertStringContainsString('Check $formUri', $message, $check);
            self::assertStringNotContainsString('RequestResetMiddleware', $message, $check);
            self::assertStringNotContainsString('Twig', $message, $check);
        }
    }

    #[DataProvider('checksThatPost')]
    public function testRejectionTheCallerDidNotDescribeIsNotBlamedOnTheWiring(string $check): void
    {
        $message = self::failureOf(self::checksOn(self::guardAnswering(403)), $check);

        self::assertStringContainsString('POST /submit with no token', $message);
        self::assertStringContainsString('answered HTTP 403;', $message);
        self::assertStringContainsString('isCsrfRejection', $message);
        self::assertStringContainsString('getStatusCode() === 403', $message);
        self::assertStringNotContainsString('shares one set', $message);
        self::assertStringNotContainsString('RequestResetMiddleware', $message);
    }

    public function testRejectionByRedirectIsReportedWithItsLocation(): void
    {
        $message = self::failureOf(self::checksOn(self::guardAnswering(302, '/expired')), 'assertAll');

        self::assertStringContainsString('answered HTTP 302 (Location: /expired);', $message);
        self::assertStringContainsString('isCsrfRejection', $message);
    }

    #[DataProvider('checks')]
    public function testEveryCheckPassesOnceTheCallerDescribesTheRejection(string $check): void
    {
        $this->expectNotToPerformAssertions();

        self::checksOn(
            self::guardAnswering(403),
            isCsrfRejection: static fn (ResponseInterface $response): bool => $response->getStatusCode() === 403
        )->$check();
    }

    public function testExceptionRethrownInDevelopmentIsReportedAsTheEnvironment(): void
    {
        $checks = self::checksOn(static function (App $app): void {
            self::development($app);
            // Makes RequestResetMiddleware throw on every request.
            self::container($app)->get(Twig::class)->render(new Response(), 'form.twig');
        });

        $message = self::failureOf($checks, 'assertAll');

        self::assertStringContainsString('threw LogicException', $message);
        self::assertStringContainsString('development environment', $message);
        self::assertStringContainsString('ErrorMiddleware rethrows', $message);
        self::assertStringNotContainsString('must come last', $message);
        self::assertStringNotContainsString('..', $message);
    }

    #[DataProvider('checksThatPost')]
    public function testPredicateThatMatchesAnAcceptedFormIsReported(string $check): void
    {
        if ($check === 'assertFailurePageDoesNotLeakTokens') {
            // Sends no form that should be accepted.
            $this->expectNotToPerformAssertions();
            self::checksOn(isCsrfRejection: static fn (): bool => true)->$check();

            return;
        }

        $message = self::failureOf(self::checksOn(isCsrfRejection: static fn (): bool => true), $check);

        self::assertStringContainsString('answered HTTP 200;', $message);
        self::assertStringContainsString('expected the form to be accepted', $message);
        self::assertStringContainsString('$isCsrfRejection also matches', $message);
    }

    public function testPostRouteThatFailsIsNotTakenForAnAcceptedForm(): void
    {
        $checks = self::checksOn(self::extraRoutes(...), postUri: '/broken');

        foreach (['assertFormsWorkAfterFailurePageFirst', 'assertTokensAreBoundToTheirSession'] as $check) {
            $message = self::failureOf($checks, $check);

            self::assertStringContainsString('POST /broken in', $message);
            self::assertStringContainsString('answered HTTP 500;', $message);
            self::assertStringContainsString('expected the form to be accepted', $message);
            self::assertStringContainsString('its log has the exception', $message);
        }
    }

    public function testFormWhoseSubmissionIsRejectedAfterAFailurePageIsReported(): void
    {
        $message = self::failureOf(
            self::checksOn(self::extraRoutes(...), '/stale-form'),
            'assertFormsWorkAfterFailurePageFirst'
        );

        self::assertStringContainsString('POST /submit in that session with the token from that form', $message);
        self::assertStringContainsString('answered HTTP 400;', $message);
        self::assertStringContainsString('expected the form to be accepted', $message);
    }

    public function testMadeUpTokenThatIsNotRejectedIsReported(): void
    {
        // Recognises the rejection of the form with no token, and nothing after it.
        $calls = 0;
        $checks = self::checksOn(isCsrfRejection: static function () use (&$calls): bool {
            return $calls++ === 0;
        });

        $message = self::failureOf($checks, 'assertFailurePageDoesNotLeakTokens');

        self::assertStringContainsString('POST /submit in a second session with a made-up token', $message);
        self::assertStringContainsString('expected a CSRF rejection', $message);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unusualForms(): array
    {
        return [
            'data-name and data-value attributes' => ['/data-form'],
            'unquoted and single-quoted attributes' => ['/bare-form'],
        ];
    }

    #[DataProvider('unusualForms')]
    public function testTokenIsReadFromUnusualMarkup(string $formUri): void
    {
        $this->expectNotToPerformAssertions();

        self::checksOn(self::extraRoutes(...), $formUri)->assertAll();
    }

    public function testWrongPostUriIsReported(): void
    {
        $checks = self::checksOn(postUri: '/nowhere');

        foreach (['assertFormsWorkAfterFailurePageFirst', 'assertTokensAreBoundToTheirSession', 'assertAll'] as $check) {
            $message = self::failureOf($checks, $check);

            self::assertStringContainsString('POST /nowhere in', $message);
            self::assertStringContainsString('answered HTTP 404;', $message);
            self::assertStringContainsString('Check $postUri', $message);
        }
    }

    #[DataProvider('checksThatPost')]
    public function testPostUriThatIsNotFoundBeforeTheGuardIsReported(string $check): void
    {
        $checks = self::checksOn(static function (App $app): void {
            // Outermost, as a router or a front proxy that knows no such URL would be.
            $app->add(
                fn (ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface =>
                    $request->getUri()->getPath() === '/gone' ? new Response(404) : $handler->handle($request)
            );
        }, postUri: '/gone');

        $message = self::failureOf($checks, $check);

        self::assertStringContainsString('POST /gone with no token', $message);
        self::assertStringContainsString('answered HTTP 404;', $message);
        self::assertStringContainsString('Check $postUri', $message);
    }

    public function testFactoryThatThrowsIsReportedWithItsException(): void
    {
        $thrown = new RuntimeException('Invalid CSRF storage.');
        $checks = new WorkerStackAssertions(static fn (): never => throw $thrown, '/form', '/submit');

        foreach (self::CHECKS as $check) {
            $failure = self::catchFailure($checks, $check);

            self::assertSame($thrown, $failure->getPrevious());
            self::assertStringContainsString('the app factory threw RuntimeException', $failure->getMessage());
            self::assertStringContainsString('Invalid CSRF storage. The factory must', $failure->getMessage());
            self::assertStringContainsString('without starting a session', $failure->getMessage());
        }
    }

    public function testAppWithoutAGuardInItsContainerIsReported(): void
    {
        $checks = new WorkerStackAssertions(
            static function (): App {
                $app = AppFactory::create();
                $app->get('/form', fn (ServerRequestInterface $request, ResponseInterface $response) => $response);

                return $app;
            },
            '/form',
            '/submit'
        );

        $message = self::failureOf($checks, 'assertTokensAreBoundToTheirSession');

        self::assertStringContainsString('Slim\\Csrf\\Guard could not be taken from the app\'s container', $message);
    }

    public function testResetOutsideTheErrorMiddlewareIsReportedOnlyByItsOwnCheck(): void
    {
        $checks = self::checksOn(self::resetAddedLast(...), requestReset: false);

        // Nothing throws in these, so they cannot tell.
        $checks->assertFormsWorkAfterFailurePageFirst();
        $checks->assertTokensAreBoundToTheirSession();
        $checks->assertFailurePageDoesNotLeakTokens();

        foreach ([self::RESET_CHECK, 'assertAll'] as $check) {
            $failure = self::catchFailure($checks, $check);
            $message = $failure->getMessage();

            self::assertInstanceOf(RuntimeException::class, $failure->getPrevious());
            self::assertStringContainsString('"the reset runs inside the error middleware"', $message);
            self::assertStringContainsString('GET /form with its session closed before the app runs', $message);
            self::assertStringContainsString('threw RuntimeException instead of returning a response', $message);
            self::assertStringContainsString('Invalid CSRF storage', $message);
            self::assertStringContainsString('RequestResetMiddleware is outside the error middleware', $message);
            self::assertStringContainsString('$app->add(ErrorMiddleware::class) must come last', $message);
            self::assertStringNotContainsString('..', $message);
        }
    }

    public function testMissingResetIsReportedByTheRequestThatSucceedsWithoutASession(): void
    {
        $message = self::failureOf(self::withoutReset(), self::RESET_CHECK);

        self::assertStringContainsString('GET /form with its session closed before the app runs', $message);
        self::assertStringContainsString('answered HTTP 200;', $message);
        self::assertStringContainsString('expected the app\'s error response (HTTP 5xx)', $message);
        self::assertStringContainsString('Nothing tried to bind the guard to the session', $message);
        self::assertStringContainsString('$app->add(RequestResetMiddleware::class) straight after', $message);
    }

    public function testResetCheckSaysItCannotTellInDevelopment(): void
    {
        $failure = self::catchFailure(self::checksOn(self::development(...)), self::RESET_CHECK);
        $message = $failure->getMessage();

        self::assertInstanceOf(RuntimeException::class, $failure->getPrevious());
        self::assertStringContainsString('development environment', $message);
        self::assertStringContainsString('build it for another environment in the factory', $message);
        self::assertStringNotContainsString('outside the error middleware', $message);
    }

    public function testResetCheckRunsTheWorkerLoopHookWhileTheSessionIsStillOpen(): void
    {
        $seen = [];
        $checks = new WorkerStackAssertions(
            static fn (): App => WorkerModeApp::create(),
            '/form',
            '/submit',
            beforeRequest: static function (App $app, ServerRequestInterface $request) use (&$seen): void {
                $seen[] = $request->getMethod() . ' ' . (session_status() === PHP_SESSION_ACTIVE ? 'open' : 'closed');
            }
        );

        $checks->assertResetRunsInsideErrorMiddleware();

        self::assertSame(['GET open', 'GET open'], $seen);
    }

    /**
     * @return array<string, array{bool, (Closure(App<Container>): void)|null, bool}>
     */
    public static function resetPlacements(): array
    {
        return [
            'inside the error middleware' => [true, null, true],
            'outside the error middleware' => [false, self::resetAddedLast(...), false],
            'not registered' => [false, null, false],
        ];
    }

    /**
     * @param (Closure(App<Container>): void)|null $change
     */
    #[DataProvider('resetPlacements')]
    public function testResetCheckLeavesGlobalStateAsItFoundIt(bool $requestReset, ?Closure $change, bool $passes): void
    {
        $state = self::globalState();
        $checks = self::checksOn($change, requestReset: $requestReset);

        try {
            $checks->assertResetRunsInsideErrorMiddleware();
            $passed = true;
        } catch (WorkerStackAssertionFailed) {
            $passed = false;
        }

        self::assertSame($passes, $passed);
        self::assertSame($state, self::globalState());
        $this->expectOutputString('');
    }

    public function testCheckAfterTheResetCheckGetsItsSessionBack(): void
    {
        $this->expectNotToPerformAssertions();

        $checks = self::wired();
        $checks->assertResetRunsInsideErrorMiddleware();
        // Fails on its first request if the session were still being closed before the app runs.
        $checks->assertTokensAreBoundToTheirSession();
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

    /**
     * @param (Closure(App<Container>): void)|null $change Applied to each fixture app the factory builds.
     * @param (Closure(ResponseInterface): bool)|null $isCsrfRejection
     */
    private static function checksOn(
        ?Closure $change = null,
        string $formUri = '/form',
        string $postUri = '/submit',
        ?Closure $isCsrfRejection = null,
        bool $requestReset = true,
    ): WorkerStackAssertions {
        return new WorkerStackAssertions(
            static function () use ($change, $requestReset): App {
                $app = WorkerModeApp::create($requestReset);
                if ($change instanceof Closure) {
                    $change($app);
                }

                return $app;
            },
            $formUri,
            $postUri,
            $isCsrfRejection
        );
    }

    /**
     * @param App<Container> $app
     */
    private static function container(App $app): Container
    {
        // Not an assertion: some callers expect none to be performed.
        return $app->getContainer() ?? throw new LogicException('The fixture app has no container.');
    }

    /**
     * @param App<Container> $app
     */
    private static function development(App $app): void
    {
        self::container($app)->set(FrameworkConfig::class, new FrameworkConfig(
            rootPath: __DIR__,
            environment: 'development',
            templatesPath: __DIR__ . '/../Fixtures/templates/worker-mode',
        ));
    }

    /**
     * For an app built without the reset middleware: added last, it is outside ErrorMiddleware.
     *
     * @param App<Container> $app
     */
    private static function resetAddedLast(App $app): void
    {
        $app->add(RequestResetMiddleware::class);
    }

    /**
     * @return Closure(App<Container>): void
     */
    private static function guardAnswering(int $status, ?string $location = null): Closure
    {
        return static function (App $app) use ($status, $location): void {
            self::container($app)->set(Guard::class, \DI\factory(
                static function (ResponseFactoryInterface $responseFactory) use ($status, $location): Guard {
                    $guard = new Guard($responseFactory);
                    $guard->setPersistentTokenMode(true);
                    $guard->setFailureHandler(static function () use ($responseFactory, $status, $location) {
                        $response = $responseFactory->createResponse($status);

                        return $location === null ? $response : $response->withHeader('Location', $location);
                    });

                    return $guard;
                }
            ));
        };
    }

    /**
     * @param App<Container> $app
     */
    private static function extraRoutes(App $app): void
    {
        $app->get('/account', fn (ResponseInterface $response): ResponseInterface =>
            $response->withStatus(302)->withHeader('Location', '/login'));
        $app->post('/broken', fn (): never => throw new RuntimeException('The handler failed.'));

        $form = static function (string $markup): Closure {
            return function (ServerRequestInterface $request, ResponseInterface $response) use ($markup) {
                $response->getBody()->write(sprintf(
                    $markup,
                    $request->getAttribute('csrf_name'),
                    $request->getAttribute('csrf_value')
                ));

                return $response;
            };
        };
        // The token of no session at all.
        $app->get('/stale-form', $form(
            '<input type="hidden" name="csrf_name" value="unknown"><input type="hidden" name="csrf_value" value="wrong">'
        ));
        $app->get('/data-form', $form(
            '<input type="hidden" data-name="decoy" name="csrf_name" value="%s" data-value="decoy">'
            . '<input data-value="decoy" value="%s" name="csrf_value" data-name="decoy" type="hidden">'
        ));
        $app->get('/bare-form', $form(
            "<INPUT type=hidden name=csrf_name value=%s><input type='hidden' name='csrf_value' value='%s' />"
        ));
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
