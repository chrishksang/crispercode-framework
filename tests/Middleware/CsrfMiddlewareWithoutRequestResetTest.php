<?php

declare(strict_types=1);

namespace Tests\CrisperCode\Middleware;

use CrisperCode\Testing\MultiRequestHarness;
use DI\Container;
use LogicException;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use ReflectionProperty;
use Slim\App;
use Slim\Psr7\Response;
use Slim\Views\Twig;
use Tests\CrisperCode\Fixtures\RecordingLogger;
use Tests\CrisperCode\Fixtures\WorkerModeApp;
use Twig\Environment;

/**
 * Apps that have not adopted RequestResetMiddleware. Whether CsrfMiddleware
 * can set the csrf global then depends on whether the global was still
 * registered when the view first rendered; when it was not, the request must
 * fail and not go on to render forms without their CSRF fields.
 */
class CsrfMiddlewareWithoutRequestResetTest extends TestCase
{
    /** @var list<MultiRequestHarness> */
    private array $harnesses = [];

    protected function tearDown(): void
    {
        foreach ($this->harnesses as $harness) {
            $harness->close();
        }
        $this->harnesses = [];
    }

    public function testViewFromTwigFactoryWithItsGlobalsLeftAloneIsUnaffected(): void
    {
        $app = WorkerModeApp::create(requestReset: false);
        $harness = $this->harness($app);

        // The first template rendered is the guard's failure page.
        self::assertSame(400, $harness->post('/submit')->getStatusCode(), WorkerModeApp::lastError($app));

        $session = $harness->newSessionId();
        $form = $harness->get('/form', $session);
        self::assertSame(200, $form->getStatusCode(), WorkerModeApp::lastError($app));
        $token = WorkerModeApp::csrfFields($form);
        self::assertNotSame('', $token['csrf_name'] ?? '');
        self::assertNotSame('', $token['csrf_value'] ?? '');

        self::assertSame(200, $harness->post('/submit', $token, $session)->getStatusCode());
    }

    public function testWorkerLoopThatEmptiesTwigsGlobalsFailsEveryRequestPastTheGuardOnceAPageRenderedFirst(): void
    {
        $logger = new RecordingLogger();
        $app = WorkerModeApp::create(requestReset: false, logger: $logger);
        $harness = $this->harness($app, emptyGlobalsEachRequest: true);

        // The first template rendered is the guard's failure page, with no csrf global.
        self::assertSame(400, $harness->post('/submit')->getStatusCode(), WorkerModeApp::lastError($app));

        foreach (['/form', '/health', '/form'] as $uri) {
            $response = $harness->get($uri);

            self::assertSame(500, $response->getStatusCode(), $uri);
            self::assertThemedErrorPage($response);
            self::assertStringNotContainsString('<button type="submit">Save</button>', (string) $response->getBody());
            self::assertStringContainsString('The csrf Twig global could not be set', WorkerModeApp::lastError($app));
            self::assertStringContainsString('RequestResetMiddleware', WorkerModeApp::lastError($app));
        }

        // The guard runs before CsrfMiddleware, so what it rejects is still answered by its own page.
        self::assertSame(400, $harness->post('/submit')->getStatusCode());

        $reported = array_filter(
            $logger->records,
            static fn (array $record): bool => $record['level'] === 'error'
                && str_contains((string) ($record['context']['message'] ?? ''), 'The csrf Twig global could not be set')
        );
        self::assertCount(3, $reported);
    }

    public function testWorkerLoopThatEmptiesTwigsGlobalsIsServedWhileNoPageRendersBeforeTheMiddleware(): void
    {
        $app = WorkerModeApp::create(requestReset: false);
        $harness = $this->harness($app, emptyGlobalsEachRequest: true);

        // The thread's first render comes in a request CsrfMiddleware has already run in, so Twig starts
        // with the global and emptying the unresolved ones afterwards no longer removes it.
        $form = $harness->get('/form');
        self::assertSame(200, $form->getStatusCode(), WorkerModeApp::lastError($app));
        self::assertNotSame('', WorkerModeApp::csrfFields($form)['csrf_value'] ?? '');

        self::assertSame(400, $harness->post('/submit')->getStatusCode());

        $form = $harness->get('/form');
        self::assertSame(200, $form->getStatusCode(), WorkerModeApp::lastError($app));
        self::assertNotSame('', WorkerModeApp::csrfFields($form)['csrf_value'] ?? '');
    }

    public function testAnEarlierRequestThatRenderedNothingDoesNotKeepTheGlobalRegistered(): void
    {
        $app = WorkerModeApp::create(requestReset: false);
        $harness = $this->harness($app, emptyGlobalsEachRequest: true);

        // CsrfMiddleware runs and sets the global, but nothing renders: the loop empties it again.
        self::assertSame(200, $harness->get('/health')->getStatusCode(), WorkerModeApp::lastError($app));
        // The first render, in a request that does not get as far as CsrfMiddleware.
        self::assertSame(400, $harness->post('/submit')->getStatusCode(), WorkerModeApp::lastError($app));

        $response = $harness->get('/form');

        self::assertSame(500, $response->getStatusCode());
        self::assertStringContainsString('The csrf Twig global could not be set', WorkerModeApp::lastError($app));
    }

    public function testViewRenderedWithoutTheGlobalBeforeTheFirstRequestFailsEveryRequestPastTheGuard(): void
    {
        $app = WorkerModeApp::create(requestReset: false);
        self::renderWithoutCsrfGlobal($app);
        $harness = $this->harness($app);

        foreach (['/form', '/health'] as $uri) {
            $response = $harness->get($uri);

            self::assertSame(500, $response->getStatusCode(), $uri);
            self::assertThemedErrorPage($response);
            self::assertStringContainsString('The csrf Twig global could not be set', WorkerModeApp::lastError($app));
        }

        self::assertSame(400, $harness->post('/submit')->getStatusCode());
    }

    public function testViewRenderedBeforeTheFirstRequestIsUnaffectedWhenTwigFactoryRegisteredTheGlobal(): void
    {
        $app = WorkerModeApp::create(requestReset: false);
        self::twig($app)->render(new Response(), 'form.twig');
        $harness = $this->harness($app);

        $form = $harness->get('/form');

        self::assertSame(200, $form->getStatusCode(), WorkerModeApp::lastError($app));
        self::assertNotSame('', WorkerModeApp::csrfFields($form)['csrf_value'] ?? '');
    }

    public function testErrorPageFallsBackToPlainHtmlWhenItsTemplateNeedsTheMissingGlobal(): void
    {
        $app = WorkerModeApp::create(requestReset: false);
        // With strict variables, error.twig cannot print the csrf fields it has no global for. Its other
        // global, is_admin, stays registered, so csrf is all the template lacks.
        self::twig($app)->getEnvironment()->enableStrictVariables();
        self::renderWithoutCsrfGlobal($app);
        $harness = $this->harness($app);

        // A route that renders nothing itself: the only failure is CsrfMiddleware's.
        $response = $harness->get('/health');

        self::assertSame(500, $response->getStatusCode());
        self::assertStringContainsString('<title>Error - WorkerModeApp</title>', (string) $response->getBody());
        self::assertStringNotContainsString('<form', (string) $response->getBody());
    }

    public function testStrictErrorPageRendersWhenOnlyTheCsrfGlobalIsRegistered(): void
    {
        $app = WorkerModeApp::create(requestReset: false);
        $environment = self::twig($app)->getEnvironment();
        $environment->enableStrictVariables();
        $environment->addGlobal('is_admin', false);
        $harness = $this->harness($app);

        // A method the route does not take: the error middleware renders error.twig for it.
        $response = $harness->get('/submit');

        self::assertSame(405, $response->getStatusCode());
        self::assertStringContainsString('<h1>Method Not Allowed</h1>', (string) $response->getBody());
    }

    public function testJsonClientIsAnsweredInJson(): void
    {
        $app = WorkerModeApp::create(requestReset: false);
        self::renderWithoutCsrfGlobal($app);
        $harness = $this->harness($app);

        $response = $harness->get('/health', null, ['Accept' => 'application/json']);

        self::assertSame(500, $response->getStatusCode());
        self::assertSame('{"error":"Internal server error"}', (string) $response->getBody());
    }

    public function testExceptionLeavesTheAppInDevelopment(): void
    {
        $app = WorkerModeApp::create(requestReset: false, environment: 'development');
        self::renderWithoutCsrfGlobal($app);
        $harness = $this->harness($app);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The csrf Twig global could not be set');

        $harness->get('/form');
    }

    /**
     * @param App<Container> $app
     * @param bool $emptyGlobalsEachRequest What the worker loop of an app without the middleware did
     *        to keep one request's globals from the next.
     */
    private function harness(App $app, bool $emptyGlobalsEachRequest = false): MultiRequestHarness
    {
        $harness = new MultiRequestHarness(
            $app,
            $emptyGlobalsEachRequest ? static fn () => self::emptyGlobals($app) : null
        );
        $this->harnesses[] = $harness;

        return $harness;
    }

    /**
     * Leaves the view as one that was not built with TwigFactory and rendered while the app booted.
     * The app's own global is registered, as where such an app builds its view.
     *
     * @param App<Container> $app
     */
    private static function renderWithoutCsrfGlobal(App $app): void
    {
        self::emptyGlobals($app);
        self::twig($app)->getEnvironment()->addGlobal('is_admin', false);
        self::twig($app)->getEnvironment()->createTemplate('boot')->render();
    }

    /**
     * @param App<Container> $app
     */
    private static function emptyGlobals(App $app): void
    {
        $globals = new ReflectionProperty(Environment::class, 'globals');
        $globals->setValue(self::twig($app)->getEnvironment(), []);
    }

    /**
     * @param App<Container> $app
     */
    private static function twig(App $app): Twig
    {
        $twig = $app->getContainer()?->get(Twig::class);
        self::assertInstanceOf(Twig::class, $twig);

        return $twig;
    }

    private static function assertThemedErrorPage(ResponseInterface $response): void
    {
        $body = (string) $response->getBody();
        self::assertStringContainsString('<h1>Oops! Something went wrong</h1>', $body);
        self::assertStringContainsString('<p>500</p>', $body);
        self::assertSame(['' => ''], WorkerModeApp::csrfFields($response));
    }
}
