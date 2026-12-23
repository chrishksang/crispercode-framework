<?php

declare(strict_types=1);

namespace Tests\CrisperCode\Twig;

use CrisperCode\Testing\MultiRequestHarness;
use DI\Container;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use ReflectionProperty;
use Slim\App;
use Slim\Psr7\Response;
use Slim\Views\Twig;
use Tests\CrisperCode\Fixtures\RecordingLogger;
use Tests\CrisperCode\Fixtures\WorkerModeApp;
use Twig\Environment;

/**
 * One app instance serving several requests, as under a long-running worker:
 * Twig globals must follow each request whatever was rendered first, and
 * must not keep a value from the request before.
 */
class TwigGlobalDefaultsTest extends TestCase
{
    /** @var App<Container> */
    private App $app;

    private MultiRequestHarness $harness;

    protected function setUp(): void
    {
        $this->app = WorkerModeApp::create();
        $this->harness = new MultiRequestHarness($this->app);
    }

    protected function tearDown(): void
    {
        $this->harness->close();
    }

    public function testFormsKeepCsrfFieldsWhenFirstRenderIsTheGuardFailurePage(): void
    {
        // The very first request this app serves is rejected by the guard,
        // so the first template rendered is the failure page.
        $rejected = $this->harness->post('/submit');
        self::assertSame(400, $rejected->getStatusCode(), WorkerModeApp::lastError($this->app));
        self::assertStringContainsString('That form has expired', (string) $rejected->getBody());

        $form = $this->harness->get('/form');

        self::assertSame(200, $form->getStatusCode(), WorkerModeApp::lastError($this->app));
        $fields = WorkerModeApp::csrfFields($form);
        self::assertNotSame('', $fields['csrf_name'] ?? '', 'The form was rendered without a CSRF token name.');
        self::assertNotSame('', $fields['csrf_value'] ?? '', 'The form was rendered without a CSRF token value.');
    }

    public function testFormRenderedAfterAFailurePageCanBeSubmitted(): void
    {
        $this->harness->post('/submit');

        $visitor = $this->harness->newSessionId();
        $fields = WorkerModeApp::csrfFields($this->harness->get('/form', $visitor));
        $response = $this->harness->post('/submit', $fields, $visitor);

        self::assertSame(200, $response->getStatusCode(), WorkerModeApp::lastError($this->app));
        self::assertSame('saved', (string) $response->getBody());
    }

    public function testAppGlobalSetInOneRequestIsBackToItsDefaultInTheNext(): void
    {
        $admin = $this->harness->get('/admin');
        self::assertSame(200, $admin->getStatusCode(), WorkerModeApp::lastError($this->app));
        self::assertStringContainsString('admin: yes', (string) $admin->getBody());

        // Neither path reaches the code that sets is_admin: the guard
        // rejects the first before any route runs, the second never sets it.
        $rejected = $this->harness->post('/submit');
        self::assertSame(400, $rejected->getStatusCode(), WorkerModeApp::lastError($this->app));
        self::assertStringContainsString('admin: no', (string) $rejected->getBody());

        $form = $this->harness->get('/form');
        self::assertSame(200, $form->getStatusCode(), WorkerModeApp::lastError($this->app));
        self::assertStringContainsString('admin: no', (string) $form->getBody());
    }

    public function testAppGlobalCanBeSetAfterAnotherPageWasRenderedFirst(): void
    {
        // The first render initialises Twig; is_admin is set only afterwards.
        self::assertSame(400, $this->harness->post('/submit')->getStatusCode(), WorkerModeApp::lastError($this->app));

        $admin = $this->harness->get('/admin');

        self::assertSame(200, $admin->getStatusCode(), WorkerModeApp::lastError($this->app));
        self::assertStringContainsString('admin: yes', (string) $admin->getBody());
    }

    public function testFailurePageShownToOneSessionDoesNotCarryTheTokenIssuedToAnother(): void
    {
        $alice = $this->harness->newSessionId();
        $bob = $this->harness->newSessionId();
        $token = WorkerModeApp::csrfFields($this->harness->get('/form', $alice));
        self::assertNotSame('', $token['csrf_name'] ?? '');
        self::assertNotSame('', $token['csrf_value'] ?? '');

        // Rejected by the guard, so nothing sets the csrf global for this request before the page renders.
        $rejected = $this->harness->post('/submit', ['csrf_name' => 'unknown', 'csrf_value' => 'wrong'], $bob);

        self::assertSame(400, $rejected->getStatusCode(), WorkerModeApp::lastError($this->app));
        $page = (string) $rejected->getBody();
        self::assertStringNotContainsString($token['csrf_name'], $page);
        self::assertStringNotContainsString($token['csrf_value'], $page);
        self::assertSame(['csrf_name' => '', 'csrf_value' => ''], WorkerModeApp::csrfFields($rejected));
    }

    public function testRenderingBeforeTheFirstRequestFailsEveryRequestAndSaysWhy(): void
    {
        // The reset middleware registers the app's globals when it first runs. A template rendered before
        // that leaves Twig unable to take them, which is a mistake in the app's wiring and is reported as one.
        $logger = new RecordingLogger();
        $app = WorkerModeApp::create(logger: $logger);
        $container = $app->getContainer();
        self::assertNotNull($container);
        $container->get(Twig::class)->render(new Response(), 'form.twig');
        $harness = new MultiRequestHarness($app);

        try {
            self::assertSame(500, $harness->get('/health')->getStatusCode());
            self::assertSame(500, $harness->get('/form')->getStatusCode());
        } finally {
            $harness->close();
        }

        $failures = array_column(array_column($logger->records, 'context'), 'message');
        self::assertCount(2, $failures);
        self::assertSame(['Unhandled exception', 'Unhandled exception'], $logger->messages(LogLevel::ERROR));
        self::assertStringContainsString('"is_admin"', $failures[0]);
        self::assertStringContainsString('before RequestResetMiddleware first ran', $failures[0]);
        self::assertStringContainsString('where the view is built', $failures[0]);
        self::assertSame($failures[0], $failures[1]);
    }

    public function testWorkerLoopThatStillEmptiesTwigsGlobalsDoesNoHarm(): void
    {
        // What an app's worker loop may have done before it adopted the middleware, and not yet removed.
        $app = WorkerModeApp::create();
        $container = $app->getContainer();
        self::assertNotNull($container);
        $harness = new MultiRequestHarness($app, static function () use ($container): void {
            $globals = new ReflectionProperty(Environment::class, 'globals');
            $globals->setValue($container->get(Twig::class)->getEnvironment(), []);
        });

        try {
            self::assertSame(200, $harness->get('/health')->getStatusCode(), WorkerModeApp::lastError($app));
            self::assertSame(400, $harness->post('/submit')->getStatusCode(), WorkerModeApp::lastError($app));

            $admin = $harness->get('/admin');
            self::assertSame(200, $admin->getStatusCode(), WorkerModeApp::lastError($app));
            self::assertStringContainsString('admin: yes', (string) $admin->getBody());

            $form = $harness->get('/form');
            self::assertSame(200, $form->getStatusCode(), WorkerModeApp::lastError($app));
            self::assertStringContainsString('admin: no', (string) $form->getBody());
            self::assertNotSame('', WorkerModeApp::csrfFields($form)['csrf_value'] ?? '');
        } finally {
            $harness->close();
        }
    }

    public function testGlobalsAlsoRegisteredWhereTheViewIsBuiltSurviveAnEarlyRender(): void
    {
        $app = WorkerModeApp::create();
        $container = $app->getContainer();
        self::assertNotNull($container);
        $twig = $container->get(Twig::class);
        // What an app does right after TwigFactory::create() to rule the failure above out.
        $twig->getEnvironment()->addGlobal('is_admin', false);
        $twig->render(new Response(), 'form.twig');
        $harness = new MultiRequestHarness($app);

        try {
            $admin = $harness->get('/admin');
            self::assertSame(200, $admin->getStatusCode(), WorkerModeApp::lastError($app));
            self::assertStringContainsString('admin: yes', (string) $admin->getBody());

            $form = $harness->get('/form');
            self::assertSame(200, $form->getStatusCode(), WorkerModeApp::lastError($app));
            self::assertStringContainsString('admin: no', (string) $form->getBody());
            self::assertNotSame('', WorkerModeApp::csrfFields($form)['csrf_value'] ?? '');
        } finally {
            $harness->close();
        }
    }
}
