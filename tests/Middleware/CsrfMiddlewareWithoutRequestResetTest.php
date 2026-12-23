<?php

declare(strict_types=1);

namespace Tests\CrisperCode\Middleware;

use CrisperCode\Testing\MultiRequestHarness;
use DI\Container;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Slim\App;
use Slim\Views\Twig;
use Tests\CrisperCode\Fixtures\WorkerModeApp;
use Twig\Environment;

/**
 * An app that has not adopted RequestResetMiddleware and whose worker loop
 * empties Twig's globals before each request instead. That removes the csrf
 * global TwigFactory registered, so the view can render without it, and it
 * cannot be added afterwards. Such an app must keep answering requests.
 */
class CsrfMiddlewareWithoutRequestResetTest extends TestCase
{
    /** @var App<Container> */
    private App $app;

    private MultiRequestHarness $harness;
    private string $errorLog;
    private string $previousErrorLog;

    protected function setUp(): void
    {
        // The fixture autowires CsrfMiddleware, as the apps do, which gives it
        // no logger: its report goes to PHP's error log.
        $this->errorLog = (string) tempnam(sys_get_temp_dir(), 'csrf-middleware-test-');
        $this->previousErrorLog = (string) ini_set('error_log', $this->errorLog);

        $this->app = WorkerModeApp::create(requestReset: false);
        $container = $this->app->getContainer();
        self::assertNotNull($container);

        $this->harness = new MultiRequestHarness($this->app, static function () use ($container): void {
            $globals = new ReflectionProperty(Environment::class, 'globals');
            $globals->setValue($container->get(Twig::class)->getEnvironment(), []);
        });
    }

    protected function tearDown(): void
    {
        $this->harness->close();
        ini_set('error_log', $this->previousErrorLog);
        unlink($this->errorLog);
    }

    public function testRequestsAreStillServedWhenTheCsrfGlobalCannotBeSet(): void
    {
        // The first template rendered is the guard's failure page, with no csrf global.
        self::assertSame(400, $this->harness->post('/submit')->getStatusCode(), WorkerModeApp::lastError($this->app));

        $health = $this->harness->get('/health');
        self::assertSame(200, $health->getStatusCode(), WorkerModeApp::lastError($this->app));
        self::assertSame('ok', (string) $health->getBody());

        $form = $this->harness->get('/form');
        self::assertSame(200, $form->getStatusCode(), WorkerModeApp::lastError($this->app));
        self::assertStringContainsString('<button type="submit">Save</button>', (string) $form->getBody());
    }

    public function testTheMissingCsrfGlobalIsReportedOnEachRequest(): void
    {
        $this->harness->post('/submit');
        self::assertSame('', (string) file_get_contents($this->errorLog));

        $this->harness->get('/health');
        $this->harness->get('/form');

        $logged = (string) file_get_contents($this->errorLog);
        self::assertSame(2, substr_count($logged, 'The csrf Twig global could not be set'));
        self::assertSame(2, substr_count($logged, 'RequestResetMiddleware'));
    }
}
