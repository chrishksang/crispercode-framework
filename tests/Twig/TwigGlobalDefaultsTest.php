<?php

declare(strict_types=1);

namespace Tests\CrisperCode\Twig;

use CrisperCode\Testing\MultiRequestHarness;
use PHPUnit\Framework\TestCase;
use Tests\CrisperCode\Fixtures\WorkerModeApp;

/**
 * One app instance serving several requests, as under a long-running worker:
 * Twig globals must follow each request whatever was rendered first, and
 * must not keep a value from the request before.
 */
class TwigGlobalDefaultsTest extends TestCase
{
    private MultiRequestHarness $harness;

    protected function setUp(): void
    {
        $this->harness = new MultiRequestHarness(WorkerModeApp::create());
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
        self::assertSame(400, $rejected->getStatusCode());
        self::assertStringContainsString('That form has expired', (string) $rejected->getBody());

        $form = $this->harness->get('/form');

        self::assertSame(200, $form->getStatusCode());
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

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('saved', (string) $response->getBody());
    }

    public function testAppGlobalSetInOneRequestIsBackToItsDefaultInTheNext(): void
    {
        $admin = $this->harness->get('/admin');
        self::assertSame(200, $admin->getStatusCode());
        self::assertStringContainsString('admin: yes', (string) $admin->getBody());

        // Neither path reaches the code that sets is_admin: the guard
        // rejects the first before any route runs, the second never sets it.
        $rejected = $this->harness->post('/submit');
        self::assertSame(400, $rejected->getStatusCode());
        self::assertStringContainsString('admin: no', (string) $rejected->getBody());

        $form = $this->harness->get('/form');
        self::assertSame(200, $form->getStatusCode());
        self::assertStringContainsString('admin: no', (string) $form->getBody());
    }

    public function testAppGlobalCanBeSetAfterAnotherPageWasRenderedFirst(): void
    {
        // The first render initialises Twig; is_admin is set only afterwards.
        self::assertSame(400, $this->harness->post('/submit')->getStatusCode());

        $admin = $this->harness->get('/admin');

        self::assertSame(200, $admin->getStatusCode());
        self::assertStringContainsString('admin: yes', (string) $admin->getBody());
    }
}
