<?php

declare(strict_types=1);

namespace Tests\CrisperCode\Service;

use CrisperCode\Config\FrameworkConfig;
use CrisperCode\Entity\User;
use CrisperCode\EntityFactory;
use CrisperCode\EntityManager\LoginAttemptManager;
use CrisperCode\EntityManager\RememberTokenManager;
use CrisperCode\Middleware\AuthMiddleware;
use CrisperCode\Sentry\TracedAuthService;
use CrisperCode\Service\AuthService;
use CrisperCode\Testing\MultiRequestHarness;
use CrisperCode\Utils\IpAddressHelper;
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

    private static string $passwordHash;

    private MeekroDB $db;
    private EntityFactory $entityFactory;
    private User $user;

    /** Built by the most recent harness request. */
    private CookieRecordingAuthService $lastService;

    public static function setUpBeforeClass(): void
    {
        self::$passwordHash = password_hash(self::PASSWORD, PASSWORD_DEFAULT);
    }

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

        $this->user = TestDataFactory::createUser($this->db, [
            'email' => self::EMAIL,
            'password_hash' => self::$passwordHash,
        ]);
        $this->assertFalse($this->user->emailVerified);
    }

    protected function tearDown(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
        // A session that a test closed is still on disk, and would be opened again by the next one.
        session_id('');
        $_SESSION = [];

        unset($_COOKIE[RememberTokenManager::COOKIE_NAME]);
    }

    public function testByDefaultAnUnverifiedUserLogsIn(): void
    {
        $authService = $this->authService();

        $result = $authService->attemptLogin(self::EMAIL, self::PASSWORD, self::IP, true);

        $this->assertTrue($result['success']);
        $this->assertTrue($authService->isLoggedIn());
    }

    public function testByDefaultAnUnverifiedUsersRememberMeLoginIsAccepted(): void
    {
        $this->presentRememberCookie();

        $this->assertTrue($this->authService()->attemptRememberMeLogin('Mozilla/5.0', self::IP));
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
        $this->assertSame(1, $this->tokenCount());
    }

    public function testRememberMeLoginIsRefusedAndItsTokenRevoked(): void
    {
        $this->presentRememberCookie();
        $authService = $this->authService(true);

        $this->assertFalse($authService->attemptRememberMeLogin('Mozilla/5.0', self::IP));

        $this->assertNoAuthenticatedSession($authService);
        $this->assertSame(0, $this->tokenCount());
        $last = end($authService->cookies);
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

    public function testNoCallerGetsAnUnverifiedUser(): void
    {
        $this->authService()->login($this->user, true, 'Mozilla/5.0', self::IP);
        $authService = $this->authService(true);

        $this->assertNull($authService->getUser());
        $this->assertFalse($authService->isLoggedIn());
        $this->assertNoAuthenticatedSession($authService);
        $this->assertSame(0, $this->tokenCount());
        $this->assertSame('', end($authService->cookies)['value']);
    }

    public function testARequestWhoseSessionWasEndedDoesNotContinueAsAnotherAccount(): void
    {
        $other = TestDataFactory::createUser($this->db, ['email' => 'other@example.com']);
        $other->markEmailVerified();
        $other->save();
        // The browser still has the remember-me cookie of whoever used it before.
        $earlier = $this->authService();
        $earlier->login($other, true, 'Mozilla/5.0', self::IP);
        $_COOKIE[RememberTokenManager::COOKIE_NAME] = end($earlier->cookies)['value'];
        $_SESSION = [];
        $this->authService()->login($this->user, false, 'Mozilla/5.0', self::IP);
        $authService = $this->authService(true);

        $this->assertNull($authService->getUser());
        $this->assertFalse($authService->attemptRememberMeLogin('Mozilla/5.0', self::IP));
        $this->assertNoAuthenticatedSession($authService);

        $authService->resetState();
        $this->assertTrue($authService->attemptRememberMeLogin('Mozilla/5.0', self::IP));
    }

    public function testALogoutOverrideMayAskForTheUser(): void
    {
        $this->authService()->login($this->user, false, 'Mozilla/5.0', self::IP);
        $authService = new class (
            $this->entityFactory,
            new LoginAttemptManager($this->db, $this->entityFactory),
            new RememberTokenManager($this->db, $this->entityFactory),
            new NullLogger(),
            true
        ) extends AuthService {
            public int $logouts = 0;

            public function logout(bool $everywhere = false): void
            {
                $this->logouts++;
                $this->getUser();
                parent::logout($everywhere);
            }

            protected function sendRememberCookie(string $value, int $expires): void
            {
            }
        };

        $this->assertNull($authService->getUser());
        $this->assertSame(1, $authService->logouts);
    }

    public function testAnUnverifiedSessionThatIsAlreadyClosedIsRefusedWithoutAWarning(): void
    {
        $this->authService()->login($this->user, true, 'Mozilla/5.0', self::IP);
        $authService = $this->authService(true);
        session_write_close();

        $this->assertNull($authService->getUser());
        $this->assertSame([], array_intersect(self::AUTH_KEYS, array_keys($_SESSION)));
        $this->assertSame(0, $this->tokenCount());
    }

    public function testLoggingAnUnverifiedUserInDirectlyDoesNotLastEvenForTheRequest(): void
    {
        $authService = $this->authService(true);

        $authService->login($this->user, true, 'Mozilla/5.0', self::IP);

        $this->assertNull($authService->getUser());
        $this->assertNoAuthenticatedSession($authService);
        $this->assertSame(0, $this->tokenCount());
    }

    public function testAnExistingSessionOfAnUnverifiedUserIsEndedByTheMiddleware(): void
    {
        $harness = new MultiRequestHarness($this->app(true));

        $harness->post('/session');
        $sessionId = (string) $harness->lastSessionId();
        $this->assertSame([], array_diff(self::AUTH_KEYS, array_keys($harness->sessionData($sessionId))));
        $this->assertSame(1, $this->tokenCount());

        $response = $harness->get('/me', $sessionId);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/login', $response->getHeaderLine('Location'));
        $session = $harness->sessionData((string) $harness->lastSessionId());
        $this->assertSame([], array_intersect(self::AUTH_KEYS, array_keys($session)));
        $this->assertSame('/me', $session['intended_url']);
        $this->assertSame(0, $this->tokenCount());
        $this->assertSame('', end($this->lastService->cookies)['value']);

        // Verifying afterwards does not bring the ended session back.
        $this->verifyUser();
        $this->assertSame(302, $harness->get('/me', (string) $harness->lastSessionId())->getStatusCode());
    }

    public function testAUserVerifiedBetweenRequestsIsHonouredOnTheNext(): void
    {
        $harness = new MultiRequestHarness($this->app(true));

        $harness->post('/session');
        $sessionId = (string) $harness->lastSessionId();
        $this->verifyUser();

        $response = $harness->get('/me', $sessionId);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame((string) $this->user->id, (string) $response->getBody());
        $this->assertSame(1, $this->tokenCount());
        $this->assertSame(200, $harness->get('/me', $sessionId)->getStatusCode());
    }

    public function testAUserWhoseVerificationIsWithdrawnIsRefusedOnTheNextRequest(): void
    {
        $this->verifyUser();
        $harness = new MultiRequestHarness($this->app(true));

        $harness->post('/session');
        $sessionId = (string) $harness->lastSessionId();
        $this->assertSame(200, $harness->get('/me', $sessionId)->getStatusCode());

        $this->db->query('UPDATE users SET email_verified = 0 WHERE id = %i', $this->user->id);

        $this->assertSame(302, $harness->get('/me', $sessionId)->getStatusCode());
        $this->assertSame(0, $this->tokenCount());
    }

    public function testTheMiddlewareRefusesARememberMeCookieOfAnUnverifiedUser(): void
    {
        $cookie = $this->presentRememberCookie();
        $harness = new MultiRequestHarness($this->app(true));

        $request = (new ServerRequestFactory())->createServerRequest('GET', '/me')
            ->withCookieParams([RememberTokenManager::COOKIE_NAME => $cookie]);

        $response = $harness->request($request);

        $this->assertSame(302, $response->getStatusCode());
        $session = $harness->sessionData((string) $harness->lastSessionId());
        $this->assertSame([], array_intersect(self::AUTH_KEYS, array_keys($session)));
        $this->assertSame(0, $this->tokenCount());
    }

    public function testByDefaultTheMiddlewareHonoursAnUnverifiedUsersSession(): void
    {
        $harness = new MultiRequestHarness($this->app());

        $harness->post('/session');

        $response = $harness->get('/me', (string) $harness->lastSessionId());

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(1, $this->tokenCount());
    }

    /**
     * Each request gets a new service, as under FPM. /session uses login(), which does not check.
     */
    private function app(bool ...$requireVerifiedEmail): App
    {
        $app = AppFactory::create();
        $newAuthService = fn (): CookieRecordingAuthService => $this->lastService
            = $this->authService(...$requireVerifiedEmail);

        $app->post('/session', function () use ($newAuthService): ResponseInterface {
            $newAuthService()->login($this->user, true, 'Mozilla/5.0', self::IP);
            $_SESSION['auth_encryption_key'] = str_repeat('k', 32);

            return new Response();
        });

        $app->get('/me', function (ServerRequestInterface $request): ResponseInterface {
            $response = new Response();
            $response->getBody()->write((string) $request->getAttribute('user')->id);

            return $response;
        })->add(function (ServerRequestInterface $request, $handler) use ($newAuthService): ResponseInterface {
            $ipAddressHelper = new IpAddressHelper(new FrameworkConfig(rootPath: '/tmp'), new NullLogger());

            return (new AuthMiddleware($newAuthService(), new ResponseFactory(), $ipAddressHelper))(
                $request,
                $handler
            );
        });

        return $app;
    }

    /** Called with no argument, it leaves the constructor's default in place. */
    private function authService(bool ...$requireVerifiedEmail): CookieRecordingAuthService
    {
        return new CookieRecordingAuthService(
            $this->entityFactory,
            new LoginAttemptManager($this->db, $this->entityFactory),
            new RememberTokenManager($this->db, $this->entityFactory),
            new NullLogger(),
            ...$requireVerifiedEmail
        );
    }

    private function verifyUser(): void
    {
        $this->user->markEmailVerified();
        $this->user->save();
    }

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
