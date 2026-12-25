<?php

declare(strict_types=1);

namespace Tests\CrisperCode\Middleware;

use CrisperCode\Testing\MultiRequestHarness;
use CrisperCode\Testing\WorkerStackAssertions;
use DI\Container;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\App;
use Slim\Psr7\Response;
use Slim\Views\Twig;
use Tests\CrisperCode\Fixtures\RecordingLogger;
use Tests\CrisperCode\Fixtures\WorkerModeApp;

/**
 * One app instance serving several requests, as under a long-running worker.
 */
class ContentSecurityPolicyAcrossRequestsTest extends TestCase
{
    private const string HEADER = 'Content-Security-Policy';

    /** @var App<Container> */
    private App $app;

    private MultiRequestHarness $harness;

    protected function setUp(): void
    {
        $this->app = WorkerModeApp::create(csp: true);
        $twig = $this->app->getContainer()->get(Twig::class);

        // Outside the policy middleware, as a maintenance page would be.
        $this->app->add(
            function (
                ServerRequestInterface $request,
                RequestHandlerInterface $handler
            ) use ($twig): ResponseInterface {
                if ($request->hasHeader('X-Close-Session')) {
                    session_write_close();
                }
                if ($request->hasHeader('X-Fail-Outside')) {
                    return $twig->render(new Response(503), 'error.twig', [
                        'title' => 'Down for maintenance',
                        'error_code' => 503,
                    ]);
                }

                return $handler->handle($request);
            }
        );

        $this->harness = new MultiRequestHarness($this->app);
    }

    protected function tearDown(): void
    {
        $this->harness->close();
    }

    public function testPageCarriesThePolicyAndItsNonce(): void
    {
        $response = $this->harness->get('/script');

        self::assertSame(200, $response->getStatusCode(), WorkerModeApp::lastError($this->app));
        self::assertStringStartsWith("default-src 'self'; script-src 'self' 'nonce-", $response->getHeaderLine(self::HEADER));
        self::assertFalse($response->hasHeader('Content-Security-Policy-Report-Only'));
        $this->assertBodyNonceIsTheHeaders($response);
    }

    public function testNotFoundPageCarriesThePolicyAndItsNonce(): void
    {
        $response = $this->harness->get('/no-such-page');

        self::assertSame(404, $response->getStatusCode());
        self::assertStringContainsString('window.page = "404"', (string) $response->getBody());
        $this->assertBodyNonceIsTheHeaders($response);
    }

    public function testErrorPageForAFailingControllerCarriesThePolicyAndItsNonce(): void
    {
        $response = $this->harness->get('/boom');

        self::assertSame(500, $response->getStatusCode());
        self::assertStringContainsString('The controller failed.', WorkerModeApp::lastError($this->app));
        self::assertStringContainsString('window.page = "error"', (string) $response->getBody());
        $this->assertBodyNonceIsTheHeaders($response);
    }

    public function testErrorPageForAFailingMiddlewareCarriesThePolicyAndItsNonce(): void
    {
        $response = $this->harness->get('/boom-middleware');

        self::assertSame(500, $response->getStatusCode());
        self::assertStringContainsString('A middleware inside the stack failed.', WorkerModeApp::lastError($this->app));
        $this->assertBodyNonceIsTheHeaders($response);
    }

    public function testErrorPageForARequestThatFailsBeforeTheGuardCarriesThePolicyAndItsNonce(): void
    {
        // The guard is built on the first request and needs a session then.
        $this->harness->get('/script');

        $response = $this->harness->get('/script', null, ['X-Close-Session' => '1']);

        self::assertSame(500, $response->getStatusCode());
        self::assertStringContainsString('Invalid CSRF storage', WorkerModeApp::lastError($this->app));
        $this->assertBodyNonceIsTheHeaders($response);
    }

    public function testGuardFailurePageCarriesThePolicyAndItsNonce(): void
    {
        $response = $this->harness->post('/submit');

        self::assertSame(400, $response->getStatusCode(), WorkerModeApp::lastError($this->app));
        $this->assertBodyNonceIsTheHeaders($response);
    }

    public function testNoResponseCarriesTheNonceOfAnotherRequest(): void
    {
        $alice = $this->harness->newSessionId();
        $bob = $this->harness->newSessionId();

        $responses = [
            $this->harness->get('/script', $alice),
            $this->harness->get('/script', $bob),
            $this->harness->get('/no-such-page', $alice),
            $this->harness->get('/boom', $bob),
            $this->harness->get('/script', $alice, ['X-Close-Session' => '1']),
            $this->harness->post('/submit', [], $bob),
            $this->harness->get('/boom-middleware'),
            $this->harness->get('/script', $alice),
            $this->harness->get('/script', $alice),
        ];

        $nonces = [];
        foreach ($responses as $response) {
            $nonces[] = $this->assertBodyNonceIsTheHeaders($response);
        }
        self::assertCount(count($responses), array_unique($nonces));
    }

    public function testPageRenderedOutsideTheMiddlewareHasNoNonceOfAnEarlierRequest(): void
    {
        $earlier = $this->assertBodyNonceIsTheHeaders($this->harness->get('/script'));

        $outside = $this->harness->get('/script', null, ['X-Fail-Outside' => '1']);

        self::assertSame(503, $outside->getStatusCode());
        self::assertFalse($outside->hasHeader(self::HEADER));
        self::assertStringNotContainsString($earlier, (string) $outside->getBody());
        self::assertSame([''], $this->bodyNonces($outside));

        $this->assertBodyNonceIsTheHeaders($this->harness->get('/script'));
    }

    public function testPagesGetTheirNonceWhenTheFirstRenderWasOutsideTheMiddleware(): void
    {
        // RequestResetMiddleware sets it on the next request, too late to register it.
        $this->app->getContainer()->get(Twig::class)->getEnvironment()->addGlobal('is_admin', false);

        $outside = $this->harness->get('/script', null, ['X-Fail-Outside' => '1']);
        self::assertSame([''], $this->bodyNonces($outside));

        $response = $this->harness->get('/script');

        self::assertSame(200, $response->getStatusCode(), WorkerModeApp::lastError($this->app));
        $this->assertBodyNonceIsTheHeaders($response);
    }

    public function testPolicyAControllerSetIsKept(): void
    {
        $response = $this->harness->get('/own-policy');

        self::assertSame(["default-src 'none'"], $response->getHeader(self::HEADER));
    }

    public function testResponseWithoutAPageCarriesThePolicy(): void
    {
        $response = $this->harness->get('/health');

        self::assertSame('ok', (string) $response->getBody());
        self::assertTrue($response->hasHeader(self::HEADER));
    }

    public function testWorkerStackChecksPassWithThePolicyMiddlewareOutsideTheErrorMiddleware(): void
    {
        $checks = new WorkerStackAssertions(
            static fn (): App => WorkerModeApp::create(csp: true),
            '/form',
            '/submit'
        );

        $checks->assertAll();
        $this->addToAssertionCount(1);
    }

    public function testAddedInsideTheErrorMiddlewareItFailsEveryRequest(): void
    {
        $logger = new RecordingLogger();
        $harness = new MultiRequestHarness(WorkerModeApp::create(logger: $logger, cspBeforeError: true));

        foreach (['/form', '/health'] as $uri) {
            self::assertSame(500, $harness->get($uri)->getStatusCode());
            self::assertStringContainsString(
                'add(ContentSecurityPolicyMiddleware::class) has to come after',
                (string) (end($logger->records)['context']['message'] ?? '')
            );
        }

        $harness->close();
    }

    /**
     * @return string The nonce.
     */
    private function assertBodyNonceIsTheHeaders(ResponseInterface $response): string
    {
        $header = $response->getHeaderLine(self::HEADER);
        self::assertSame(1, preg_match("/script-src 'self' 'nonce-([^']+)';/", $header, $match), 'Header: ' . $header);
        self::assertGreaterThanOrEqual(16, strlen((string) base64_decode($match[1], true)));

        $inBody = $this->bodyNonces($response);
        self::assertNotSame([], $inBody, 'The page has no script with a nonce: ' . $response->getBody());
        self::assertSame([$match[1]], array_values(array_unique($inBody)));

        return $match[1];
    }

    /**
     * @return list<string>
     */
    private function bodyNonces(ResponseInterface $response): array
    {
        preg_match_all('/<script nonce="([^"]*)">/', (string) $response->getBody(), $matches);

        return array_map(html_entity_decode(...), $matches[1]);
    }
}
