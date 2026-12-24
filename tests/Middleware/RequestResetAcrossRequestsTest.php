<?php

declare(strict_types=1);

namespace Tests\CrisperCode\Middleware;

use CrisperCode\Testing\MultiRequestHarness;
use DI\Container;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Slim\App;
use stdClass;
use Tests\CrisperCode\Fixtures\WorkerModeApp;

/**
 * One app instance serving several sessions, as under a long-running worker:
 * each session must have its own CSRF tokens and its own logged-in user.
 */
class RequestResetAcrossRequestsTest extends TestCase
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

    public function testTokenIsAcceptedInTheSessionItWasIssuedTo(): void
    {
        $alice = $this->harness->newSessionId();
        $token = $this->issueToken($alice);

        $response = $this->harness->post('/submit', $token, $alice);

        self::assertSame(200, $response->getStatusCode(), WorkerModeApp::lastError($this->app));
        self::assertSame('saved', (string) $response->getBody());
    }

    public function testTokenIssuedToOneSessionIsRejectedInAnother(): void
    {
        $alice = $this->harness->newSessionId();
        $bob = $this->harness->newSessionId();
        $token = $this->issueToken($alice);

        $response = $this->harness->post('/submit', $token, $bob);

        self::assertSame(400, $response->getStatusCode(), 'A token from one session validated in another.');
    }

    public function testTokenIsRejectedWithoutASession(): void
    {
        $token = $this->issueToken($this->harness->newSessionId());

        // No session ID: a visitor who sends no session cookie at all.
        $response = $this->harness->post('/submit', $token);

        self::assertSame(400, $response->getStatusCode(), 'A token validated for a visitor with no session.');
    }

    public function testRejectedPostsInOneSessionDoNotEvictAnotherSessionsToken(): void
    {
        $alice = $this->harness->newSessionId();
        $bob = $this->harness->newSessionId();
        $token = $this->issueToken($bob);

        // One more than the guard keeps (200), each of which stores a fresh token.
        for ($i = 0; $i < 201; $i++) {
            self::assertSame(400, $this->harness->post('/submit', [], $alice)->getStatusCode());
        }

        $response = $this->harness->post('/submit', $token, $bob);

        self::assertSame(
            200,
            $response->getStatusCode(),
            "Another session's failed posts invalidated this token. " . WorkerModeApp::lastError($this->app)
        );
    }

    public function testTokensAreStoredInTheSessionTheyWereIssuedTo(): void
    {
        $alice = $this->harness->newSessionId();
        $bob = $this->harness->newSessionId();
        $aliceToken = $this->issueToken($alice);
        $bobToken = $this->issueToken($bob);

        self::assertNotSame($aliceToken['csrf_name'], $bobToken['csrf_name']);
        self::assertSame(
            [$aliceToken['csrf_name']],
            array_keys($this->harness->sessionData($alice)['csrf'] ?? [])
        );
        self::assertSame(
            [$bobToken['csrf_name']],
            array_keys($this->harness->sessionData($bob)['csrf'] ?? [])
        );
    }

    public function testLoggedInUserOfOneSessionIsNotReturnedForAnother(): void
    {
        $alice = $this->harness->newSessionId();
        $bob = $this->harness->newSessionId();

        $login = $this->harness->post('/login', $this->issueToken($alice), $alice);
        self::assertSame(200, $login->getStatusCode(), WorkerModeApp::lastError($this->app));
        $aliceUserId = (string) $login->getBody();
        // Logging in regenerates the session ID.
        $alice = (string) $this->harness->lastSessionId();

        self::assertSame('anonymous', (string) $this->harness->get('/whoami', $bob)->getBody());
        self::assertSame('anonymous', (string) $this->harness->get('/whoami')->getBody());
        self::assertSame($aliceUserId, (string) $this->harness->get('/whoami', $alice)->getBody());
    }

    public function testCsrfGlobalIsSetOnEveryRequestWhateverWasRenderedFirst(): void
    {
        // The first template rendered is the guard's failure page, before CsrfMiddleware has run at all.
        $rejected = $this->harness->post('/submit');
        self::assertSame(400, $rejected->getStatusCode(), WorkerModeApp::lastError($this->app));
        self::assertSame(['csrf_name' => '', 'csrf_value' => ''], WorkerModeApp::csrfFields($rejected));

        $alice = $this->harness->newSessionId();
        $bob = $this->harness->newSessionId();
        $aliceToken = $this->issueToken($alice);

        self::assertSame(400, $this->harness->post('/submit', [], $bob)->getStatusCode());
        self::assertSame('ok', (string) $this->harness->get('/health')->getBody());

        $bobToken = $this->issueToken($bob);
        self::assertNotSame($aliceToken, $bobToken);

        foreach ([[$alice, $aliceToken], [$bob, $bobToken]] as [$session, $token]) {
            $saved = $this->harness->post('/submit', $token, $session);
            self::assertSame(200, $saved->getStatusCode(), WorkerModeApp::lastError($this->app));
            self::assertSame('saved', (string) $saved->getBody());
        }
    }

    public function testRequestWithoutAnActiveSessionFailsLoudly(): void
    {
        // What a worker loop that failed to start the session would hand the app.
        $worker = new stdClass();
        $worker->closeSession = false;
        $app = WorkerModeApp::create();
        $harness = new MultiRequestHarness(
            $app,
            function (ServerRequestInterface $request) use ($worker): void {
                if ($worker->closeSession) {
                    session_write_close();
                }
            }
        );

        try {
            // The guard itself needs a session to be constructed, so serve one request normally first.
            self::assertSame(200, $harness->get('/form')->getStatusCode(), WorkerModeApp::lastError($app));

            $worker->closeSession = true;
            $response = $harness->get('/form');

            // Rendered by ErrorMiddleware: the failure is reported, not hidden behind a working-looking page.
            self::assertSame(500, $response->getStatusCode());
        } finally {
            $harness->close();
        }
    }

    /**
     * @return array<string, string> The CSRF form fields issued to the session.
     */
    private function issueToken(string $sessionId): array
    {
        $response = $this->harness->get('/form', $sessionId);
        self::assertSame(200, $response->getStatusCode(), WorkerModeApp::lastError($this->app));

        $fields = WorkerModeApp::csrfFields($response);
        self::assertNotSame('', $fields['csrf_name'] ?? '');
        self::assertNotSame('', $fields['csrf_value'] ?? '');

        return $fields;
    }
}
