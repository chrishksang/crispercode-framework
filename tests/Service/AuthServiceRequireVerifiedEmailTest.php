<?php

declare(strict_types=1);

namespace Tests\CrisperCode\Service;

use CrisperCode\Entity\User;
use CrisperCode\EntityFactory;
use CrisperCode\EntityManager\LoginAttemptManager;
use CrisperCode\EntityManager\RememberTokenManager;
use CrisperCode\Middleware\AuthMiddleware;
use CrisperCode\Sentry\TracedAuthService;
use CrisperCode\Testing\MultiRequestHarness;
use MeekroDB;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\NullLogger;
use Slim\App;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use TestDataFactory;
use Tests\CrisperCode\Fixtures\CookieRecordingAuthService;

/**
 * The option to refuse users whose email is not verified, on real SQLite.
 */
class AuthServiceRequireVerifiedEmailTest extends TestCase
{
    private const EMAIL = 'someone@example.com';
    private const PASSWORD = 'correct-password';
    private const IP = '203.0.113.10';
    private const AUTH_KEYS = [
        'auth_user_id',
        'auth_session_created_at',
        'auth_remember_series',
        'auth_encryption_key',
    ];
    private const FAILURE = ['success' => false, 'error' => 'Invalid email or password.'];

    private MeekroDB $db;
    private EntityFactory $entityFactory;
    private User $user;

    /** @var list<CookieRecordingAuthService> Every service a harness request built, in order. */
    private array $services = [];

    protected function setUp(): void
    {
        if (!isSQLiteAvailable()) {
            $this->markTestSkipped('SQLite PDO extension not available');
        }

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }

        $this->db = createTestDatabase();
        seedTestDatabase($this->db);
        $this->entityFactory = new EntityFactory($this->db);
        $this->services = [];

        $this->user = TestDataFactory::createUser($this->db, [
            'email' => self::EMAIL,
            'password_hash' => password_hash(self::PASSWORD, PASSWORD_DEFAULT),
        ]);
        $this->assertFalse($this->user->emailVerified);
    }

    protected function tearDown(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }

        unset($_COOKIE[RememberTokenManager::COOKIE_NAME]);
    }

    public function testByDefaultAnUnverifiedUserLogsIn(): void
    {
        $authService = $this->authService(null);

        $result = $authService->attemptLogin(self::EMAIL, self::PASSWORD, self::IP, true);

        $this->assertTrue($result['success']);
        $this->assertTrue($authService->isLoggedIn());
        $this->assertFalse($authService->logoutIfEmailUnverified());
        $this->assertTrue($authService->isLoggedIn());
    }

    public function testByDefaultAnUnverifiedUsersRememberMeLoginIsAccepted(): void
    {
        $this->presentRememberCookie();

        $this->assertTrue($this->authService(null)->attemptRememberMeLogin('Mozilla/5.0', self::IP));
    }

    public function testLoginWithTheRightPasswordIsRefusedWithItsOwnResult(): void
    {
        $authService = $this->authService(true);

        $result = $authService->attemptLogin(self::EMAIL, self::PASSWORD, self::IP, true, 'Mozilla/5.0');

        $this->assertSame(
            [
                'success' => false,
                'error' => 'Please verify your email address before logging in.',
                'emailNotVerified' => true,
            ],
            $result
        );
        $this->assertNoAuthenticatedSession($authService);
        $this->assertSame([], $authService->cookies);
        $this->assertSame(0, $this->tokenCount());
    }

    public function testLoginWithAWrongPasswordGetsTheSameAnswerAsForAnyOtherAccount(): void
    {
        $authService = $this->authService(true);

        $this->assertSame(self::FAILURE, $authService->attemptLogin(self::EMAIL, 'wrong-password', self::IP));
        $this->assertSame(self::FAILURE, $authService->attemptLogin('nobody@example.com', self::PASSWORD, self::IP));
    }

    public function testARefusalWithTheRightPasswordIsNotRecordedAsAnAttempt(): void
    {
        $authService = $this->authService(true);
        $authService->attemptLogin(self::EMAIL, 'wrong-password', self::IP);
        $authService->attemptLogin(self::EMAIL, 'wrong-password', self::IP);

        for ($i = 1; $i <= 6; $i++) {
            $result = $authService->attemptLogin(self::EMAIL, self::PASSWORD, self::IP);
            $this->assertTrue($result['emailNotVerified'] ?? false, "Attempt {$i} was not refused as unverified.");
        }

        $this->assertSame(
            ['0', '0'],
            array_map(strval(...), $this->db->queryFirstColumn('SELECT successful FROM login_attempts'))
        );

        $this->verifyUser();
        $this->assertTrue($authService->attemptLogin(self::EMAIL, self::PASSWORD, self::IP)['success']);
    }

    public function testAVerifiedUserLogsInWithTheOptionOn(): void
    {
        $this->verifyUser();
        $authService = $this->authService(true);

        $result = $authService->attemptLogin(self::EMAIL, self::PASSWORD, self::IP, true);

        $this->assertTrue($result['success']);
        $this->assertTrue($authService->isLoggedIn());
        $this->assertFalse($authService->logoutIfEmailUnverified());
        $this->assertTrue($authService->isLoggedIn());
        $this->assertSame(1, $this->tokenCount());
    }

    public function testRememberMeLoginIsRefusedAndItsTokenRevoked(): void
    {
        $this->presentRememberCookie();
        $authService = $this->authService(true);

        $this->assertFalse($authService->attemptRememberMeLogin('Mozilla/5.0', self::IP));

        $this->assertNoAuthenticatedSession($authService);
        $this->assertSame(0, $this->tokenCount());
        $last = $authService->cookies[array_key_last($authService->cookies)];
        $this->assertSame('', $last['value']);
        $this->assertLessThan(time(), $last['expires']);
    }

    public function testRememberMeLoginOfAVerifiedUserIsAcceptedWithTheOptionOn(): void
    {
        $this->verifyUser();
        $this->presentRememberCookie();
        $authService = $this->authService(true);

        $this->assertTrue($authService->attemptRememberMeLogin('Mozilla/5.0', self::IP));
        $this->assertTrue($authService->isLoggedIn());
        $this->assertSame(1, $this->tokenCount());
    }

    public function testTheTracedServiceTakesTheOptionToo(): void
    {
        $this->presentRememberCookie();
        $authService = new TracedAuthService(
            $this->entityFactory,
            new LoginAttemptManager($this->db, $this->entityFactory),
            new RememberTokenManager($this->db, $this->entityFactory),
            new NullLogger(),
            true
        );

        $this->assertFalse($authService->attemptRememberMeLogin('Mozilla/5.0', self::IP));
        $this->assertFalse($authService->isLoggedIn());
        $this->assertSame(0, $this->tokenCount());
    }

    public function testAnExistingSessionOfAnUnverifiedUserIsEndedByTheMiddleware(): void
    {
        $harness = new MultiRequestHarness($this->app(true));

        try {
            $harness->post('/session');
            $sessionId = (string) $harness->lastSessionId();
            $this->assertSame(self::AUTH_KEYS, array_values(array_intersect(
                self::AUTH_KEYS,
                array_keys($harness->sessionData($sessionId))
            )));
            $this->assertSame(1, $this->tokenCount());

            $response = $harness->get('/me', $sessionId);

            $this->assertSame(302, $response->getStatusCode());
            $this->assertSame('/login', $response->getHeaderLine('Location'));
            $session = $harness->sessionData((string) $harness->lastSessionId());
            $this->assertSame([], array_intersect(self::AUTH_KEYS, array_keys($session)));
            $this->assertSame('/me', $session['intended_url']);
            $this->assertSame(0, $this->tokenCount());
            $cleared = $this->services[array_key_last($this->services)]->cookies;
            $this->assertSame('', $cleared[array_key_last($cleared)]['value']);

            // Verifying afterwards does not bring the ended session back.
            $this->verifyUser();
            $this->assertSame(302, $harness->get('/me', (string) $harness->lastSessionId())->getStatusCode());
        } finally {
            $harness->close();
        }
    }

    public function testAUserVerifiedBetweenRequestsIsHonouredOnTheNext(): void
    {
        $harness = new MultiRequestHarness($this->app(true));

        try {
            $harness->post('/session');
            $sessionId = (string) $harness->lastSessionId();
            $this->verifyUser();

            $response = $harness->get('/me', $sessionId);

            $this->assertSame(200, $response->getStatusCode());
            $this->assertSame((string) $this->user->id, (string) $response->getBody());
            $this->assertSame(1, $this->tokenCount());
            $this->assertSame(200, $harness->get('/me', $sessionId)->getStatusCode());
        } finally {
            $harness->close();
        }
    }

    public function testAUserWhoseVerificationIsWithdrawnIsRefusedOnTheNextRequest(): void
    {
        $this->verifyUser();
        $harness = new MultiRequestHarness($this->app(true));

        try {
            $harness->post('/session');
            $sessionId = (string) $harness->lastSessionId();
            $this->assertSame(200, $harness->get('/me', $sessionId)->getStatusCode());

            $this->db->query('UPDATE users SET email_verified = 0 WHERE id = %i', $this->user->id);

            $this->assertSame(302, $harness->get('/me', $sessionId)->getStatusCode());
            $this->assertSame(0, $this->tokenCount());
        } finally {
            $harness->close();
        }
    }

    public function testTheMiddlewareRefusesARememberMeCookieOfAnUnverifiedUser(): void
    {
        $cookie = $this->presentRememberCookie();
        unset($_COOKIE[RememberTokenManager::COOKIE_NAME]);
        $harness = new MultiRequestHarness($this->app(true));

        try {
            $request = (new ServerRequestFactory())->createServerRequest('GET', '/me')
                ->withCookieParams([RememberTokenManager::COOKIE_NAME => $cookie]);

            $response = $harness->request($request);

            $this->assertSame(302, $response->getStatusCode());
            $session = $harness->sessionData((string) $harness->lastSessionId());
            $this->assertSame([], array_intersect(self::AUTH_KEYS, array_keys($session)));
            $this->assertSame(0, $this->tokenCount());
        } finally {
            $harness->close();
        }
    }

    public function testByDefaultTheMiddlewareHonoursAnUnverifiedUsersSession(): void
    {
        $harness = new MultiRequestHarness($this->app(null));

        try {
            $harness->post('/session');

            $response = $harness->get('/me', (string) $harness->lastSessionId());

            $this->assertSame(200, $response->getStatusCode());
            $this->assertSame(1, $this->tokenCount());
        } finally {
            $harness->close();
        }
    }

    /**
     * An app with a route that starts a session without checking anything, as an app's own code
     * might, and a route behind the middleware. Each request gets a new service, as under FPM.
     */
    private function app(?bool $requireVerifiedEmail): App
    {
        $app = AppFactory::create();
        $newAuthService = fn (): CookieRecordingAuthService => $this->services[]
            = $this->authService($requireVerifiedEmail);

        $app->post('/session', function () use ($newAuthService): ResponseInterface {
            $newAuthService()->login($this->freshUser(), true, 'Mozilla/5.0', self::IP);
            $_SESSION['auth_encryption_key'] = str_repeat('k', 32);

            return new Response();
        });

        $app->get('/me', function (ServerRequestInterface $request): ResponseInterface {
            $response = new Response();
            $response->getBody()->write((string) $request->getAttribute('user')->id);

            return $response;
        })->add(function (ServerRequestInterface $request, $handler) use ($newAuthService): ResponseInterface {
            return (new AuthMiddleware($newAuthService(), new ResponseFactory()))($request, $handler);
        });

        return $app;
    }

    /**
     * @param bool|null $requireVerifiedEmail Null leaves the argument out, as an existing app does.
     */
    private function authService(?bool $requireVerifiedEmail): CookieRecordingAuthService
    {
        $arguments = [
            $this->entityFactory,
            new LoginAttemptManager($this->db, $this->entityFactory),
            new RememberTokenManager($this->db, $this->entityFactory),
            new NullLogger(),
        ];
        if ($requireVerifiedEmail !== null) {
            $arguments[] = $requireVerifiedEmail;
        }

        return new CookieRecordingAuthService(...$arguments);
    }

    private function freshUser(): User
    {
        $user = $this->entityFactory->findById(User::class, $this->user->id);
        $this->assertInstanceOf(User::class, $user);

        return $user;
    }

    private function verifyUser(): void
    {
        $user = $this->freshUser();
        $user->markEmailVerified();
        $user->save();
    }

    /**
     * Issues a remember-me token for the user and puts its cookie in the current request.
     */
    private function presentRememberCookie(): string
    {
        $issued = (new RememberTokenManager($this->db, $this->entityFactory))
            ->createToken($this->user->id, 'Mozilla/5.0', self::IP, str_repeat('k', 32));
        $cookie = RememberTokenManager::formatCookieValue($issued['series'], $issued['token']);
        $_COOKIE[RememberTokenManager::COOKIE_NAME] = $cookie;

        return $cookie;
    }

    private function assertNoAuthenticatedSession(CookieRecordingAuthService $authService): void
    {
        $this->assertSame([], array_intersect(self::AUTH_KEYS, array_keys($_SESSION)));
        $this->assertFalse($authService->isLoggedIn());
        $this->assertNull($authService->getEncryptionKey());

        $authService->resetState();
        $this->assertNull($authService->getUser());
    }

    private function tokenCount(): int
    {
        return (int) $this->db->queryFirstField('SELECT COUNT(*) FROM remember_tokens');
    }
}
