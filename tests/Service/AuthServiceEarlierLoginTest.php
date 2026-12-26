<?php

declare(strict_types=1);

namespace Tests\CrisperCode\Service;

use Closure;
use CrisperCode\Config\FrameworkConfig;
use CrisperCode\Entity\User;
use CrisperCode\EntityFactory;
use CrisperCode\EntityManager\LoginAttemptManager;
use CrisperCode\EntityManager\RememberTokenManager;
use CrisperCode\Middleware\AuthMiddleware;
use CrisperCode\Sentry\TracedAuthService;
use CrisperCode\Service\AuthService;
use CrisperCode\Utils\IpAddressHelper;
use MeekroDB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use TestDataFactory;
use Tests\CrisperCode\Fixtures\CookieRecordingAuthService;
use Tests\CrisperCode\Fixtures\RecordingLogger;

/**
 * What becomes of an earlier account's login, in the session, in the browser's
 * remember-me cookie or in both, when someone logs in, fails to, or logs out.
 */
class AuthServiceEarlierLoginTest extends TestCase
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

    private const NOT_ENDED = 'Logout without an active session: the session was not ended';

    private static string $passwordHash;

    private MeekroDB $db;
    private EntityFactory $entityFactory;
    private RememberTokenManager $tokens;
    private User $user;
    private User $earlier;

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
        $this->tokens = new RememberTokenManager($this->db, $this->entityFactory);

        $this->user = TestDataFactory::createUser($this->db, [
            'email' => self::EMAIL,
            'password_hash' => self::$passwordHash,
        ]);
        $this->earlier = TestDataFactory::createUser($this->db, ['email' => 'earlier@example.com']);
        $this->earlier->markEmailVerified();
        $this->earlier->save();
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

    /**
     * @return array<string, array{bool, bool}> Whether the earlier login is in the session, and in the cookie.
     */
    public static function earlierLogins(): array
    {
        return [
            'in the session' => [true, false],
            'in the cookie' => [false, true],
            'in both' => [true, true],
        ];
    }

    /**
     * @return iterable<string, array{bool, bool, bool}>
     */
    public static function earlierLoginsAndMethods(): iterable
    {
        foreach (self::earlierLogins() as $where => [$inSession, $inCookie]) {
            yield "attemptLogin(), {$where}" => [true, $inSession, $inCookie];
            yield "login(), {$where}" => [false, $inSession, $inCookie];
        }
    }

    #[DataProvider('earlierLoginsAndMethods')]
    public function testALoginLeavesNoEarlierLoginBehind(bool $withPassword, bool $inSession, bool $inCookie): void
    {
        $authService = $this->authService();
        $cookie = $this->earlierLogin($authService, $inSession, $inCookie);

        $this->logIn($authService, $withPassword, false);

        $this->assertSame($this->user->id, $_SESSION['auth_user_id']);
        $this->assertNull($authService->getCurrentSessionSeries());
        $this->assertSame(0, $this->tokenCount());
        // Expired for the session's login too: this request may have sent its cookie already.
        $this->assertCount(1, $authService->cookies);
        $this->assertNull($this->browserCookieAfter($authService, $cookie));
    }

    public function testALoginRevokesBothTheSessionsTokenAndADifferentOneInTheCookie(): void
    {
        $authService = $this->authService();
        $this->earlierLogin($authService, true, false);
        $cookie = $this->earlierLogin($authService, false, true);
        $this->assertSame(2, $this->tokenCount());

        $this->logIn($authService, true, false);

        $this->assertSame(0, $this->tokenCount());
        $this->assertNull($this->browserCookieAfter($authService, $cookie));
    }

    #[DataProvider('earlierLoginsAndMethods')]
    public function testARememberedLoginReplacesAnEarlierLoginsCookie(
        bool $withPassword,
        bool $inSession,
        bool $inCookie
    ): void {
        $authService = $this->authService();
        $this->earlierLogin($authService, $inSession, $inCookie);

        $this->logIn($authService, $withPassword, true);

        $this->assertCount(1, $authService->cookies, 'Only the new cookie may be sent.');
        $sent = RememberTokenManager::parseCookieValue($authService->cookies[0]['value']);
        $this->assertNotNull($sent);
        $this->assertSame($authService->getCurrentSessionSeries(), $sent['series']);
        $this->assertSame([$sent['series']], $this->db->queryFirstColumn('SELECT series FROM remember_tokens'));

        // Nothing else in the request may act on the old cookie and expire the new one.
        $this->assertFalse($authService->attemptRememberMeLogin('Mozilla/5.0', self::IP));
        $this->assertCount(1, $authService->cookies);
    }

    public function testALoginAfterThisRequestRotatedTheEarlierCookieExpiresItLast(): void
    {
        $authService = $this->authService();
        $cookie = $this->earlierLogin($authService, false, true);
        $this->assertTrue($authService->attemptRememberMeLogin('Mozilla/5.0', self::IP));
        $this->assertSame(1, $this->tokenCount(), 'A remember-me login must keep the token it has just rotated.');

        $this->logIn($authService, true, false);

        $this->assertCount(2, $authService->cookies);
        $this->assertNull($this->browserCookieAfter($authService, $cookie));
        $this->assertSame(0, $this->tokenCount());
    }

    /**
     * @return array<string, array{Closure(AuthService): mixed}>
     */
    public static function callsThatEndALogin(): array
    {
        return [
            'attemptLogin()' => [
                static fn (AuthService $service) => $service->attemptLogin(self::EMAIL, self::PASSWORD, self::IP),
            ],
            'logout()' => [static fn (AuthService $service) => $service->logout()],
        ];
    }

    /**
     * @param Closure(AuthService): mixed $endLogin
     */
    #[DataProvider('callsThatEndALogin')]
    public function testASecondRememberMeLoginAfterOneFailedIsNotTakenForTheft(Closure $endLogin): void
    {
        $authService = $this->authService($this->loggerFailingOn('Remember me login successful'));
        $this->tokens->createToken($this->earlier->id);
        $cookie = $this->earlierLogin($authService, false, true);
        $this->assertThrows(fn () => $authService->attemptRememberMeLogin('Mozilla/5.0', self::IP));

        $this->assertFalse($authService->attemptRememberMeLogin('Mozilla/5.0', self::IP));

        $this->assertSame(2, $this->tokenCount(), 'The tokens of the user\'s devices were revoked.');
        $this->assertCount(1, $authService->cookies);
        $this->assertNotNull($this->browserCookieAfter($authService, $cookie));

        // The rotated token is still found through the cookie, and only that one is revoked.
        $endLogin($authService);
        $this->assertSame(1, $this->tokenCount());
        $this->assertNull($this->browserCookieAfter($authService, $cookie));
    }

    public function testACookieReplacedInOneRequestIsReadAgainInTheNext(): void
    {
        $authService = $this->authService();
        $this->earlierLogin($authService, false, true);
        $this->refuse('DELETE', 'remember_tokens');
        $this->assertThrows(fn () => $authService->logout());
        $this->assertFalse($authService->attemptRememberMeLogin('Mozilla/5.0', self::IP));

        $authService->resetState();

        $this->assertTrue($authService->attemptRememberMeLogin('Mozilla/5.0', self::IP));
    }

    #[DataProvider('loginMethods')]
    public function testALoginRegeneratesTheSessionId(bool $withPassword): void
    {
        $authService = $this->authService();
        $sessionId = session_id();

        $this->logIn($authService, $withPassword, false);

        $this->assertSame(PHP_SESSION_ACTIVE, session_status());
        $this->assertNotSame($sessionId, session_id());
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function loginMethods(): array
    {
        return ['attemptLogin()' => [true], 'login()' => [false]];
    }

    #[DataProvider('rememberChoices')]
    public function testADirectLoginDoesNotTakeOverAnotherUsersEncryptionKey(bool $rememberMe): void
    {
        $authService = $this->authService();
        $this->earlierLogin($authService, true, true);

        $this->logIn($authService, false, $rememberMe);

        $this->assertNull($authService->getEncryptionKey());
        $this->assertSame(0, (int) $this->db->queryFirstField(
            'SELECT COUNT(*) FROM remember_tokens WHERE encrypted_key IS NOT NULL'
        ));
    }

    #[DataProvider('rememberChoices')]
    public function testADirectLoginKeepsTheUsersOwnEncryptionKey(bool $rememberMe): void
    {
        $authService = $this->authService();
        $this->logIn($authService, true, false);
        $key = $authService->getEncryptionKey();
        $this->assertNotNull($key);

        $this->logIn($authService, false, $rememberMe);

        $this->assertSame($key, $authService->getEncryptionKey());
        $this->assertSame($rememberMe ? 1 : 0, (int) $this->db->queryFirstField(
            'SELECT COUNT(*) FROM remember_tokens WHERE encrypted_key IS NOT NULL'
        ));
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function rememberChoices(): array
    {
        return ['remembered' => [true], 'not remembered' => [false]];
    }

    public function testALoginWithNoEarlierLoginSendsNoCookie(): void
    {
        $authService = $this->authService();

        $this->logIn($authService, true, false);

        $this->assertSame([], $authService->cookies);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unusableCookies(): array
    {
        return [
            'not base64' => ['%%%'],
            'no separator' => [base64_encode('no-separator')],
            'unknown series' => [base64_encode(str_repeat('a', 64) . ':token')],
        ];
    }

    #[DataProvider('unusableCookies')]
    public function testALoginExpiresACookieThatCannotBeUsed(string $cookie): void
    {
        $authService = $this->authService();
        $_COOKIE[RememberTokenManager::COOKIE_NAME] = $cookie;

        $this->logIn($authService, true, false);

        $this->assertNull($this->browserCookieAfter($authService, $cookie));
    }

    /** PHP turns a cookie named remember_me[] into an array. */
    public function testTheMiddlewareTreatsACookieThatIsNotAStringAsNoLogin(): void
    {
        $_COOKIE[RememberTokenManager::COOKIE_NAME] = ['x'];
        $middleware = new AuthMiddleware(
            $this->authService(),
            new ResponseFactory(),
            new IpAddressHelper(new FrameworkConfig(rootPath: '/tmp'), new NullLogger())
        );
        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->expects($this->never())->method('handle');

        $response = $middleware((new ServerRequestFactory())->createServerRequest('GET', '/me'), $handler);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/login', $response->getHeaderLine('Location'));
    }

    public function testTheTracedServiceTreatsACookieThatIsNotAStringAsNoLogin(): void
    {
        $_COOKIE[RememberTokenManager::COOKIE_NAME] = ['x'];
        $authService = new TracedAuthService(
            $this->entityFactory,
            new LoginAttemptManager($this->db, $this->entityFactory),
            $this->tokens,
            new NullLogger()
        );

        $this->assertFalse($authService->attemptRememberMeLogin('Mozilla/5.0', self::IP));
    }

    public function testLoggingInAndOutWorksWithACookieThatIsNotAString(): void
    {
        $_COOKIE[RememberTokenManager::COOKIE_NAME] = ['x'];
        $authService = $this->authService();

        $this->logIn($authService, true, false);
        $this->assertTrue($authService->isLoggedIn());
        $this->assertNull(
            $this->browserCookieAfter($authService, 'hidden'),
            'The array can hide a real cookie sent beside it.'
        );
        $this->logIn($authService, false, true);
        $this->assertSame(1, $this->tokenCount());
        $authService->logout();

        $this->assertNoSession($authService);
        $this->assertSame(0, $this->tokenCount());
    }

    public function testAFailedLoginReportsItsOwnExceptionWithACookieThatIsNotAString(): void
    {
        $_COOKIE[RememberTokenManager::COOKIE_NAME] = ['x'];
        $authService = $this->authService($this->loggerFailingOn('Login successful'));

        try {
            $authService->attemptLogin(self::EMAIL, self::PASSWORD, self::IP);
            $this->fail('The login was expected to throw.');
        } catch (RuntimeException $e) {
            $this->assertSame('log failed', $e->getMessage());
        }

        $this->assertNoLogin($authService, 'hidden');
    }

    /**
     * @return iterable<string, array{string, bool, bool}>
     */
    public static function refusedLogins(): iterable
    {
        foreach (self::earlierLogins() as $where => [$inSession, $inCookie]) {
            foreach (['wrong password', 'lockout', 'unverified email'] as $reason) {
                yield "{$reason}, {$where}" => [$reason, $inSession, $inCookie];
            }
        }
    }

    #[DataProvider('refusedLogins')]
    public function testARefusedLoginLeavesAnEarlierLoginAlone(string $reason, bool $inSession, bool $inCookie): void
    {
        $authService = $this->authService(requireVerifiedEmail: $reason === 'unverified email');
        $this->earlierLogin($authService, $inSession, $inCookie);
        $session = $_SESSION;
        $tokenCount = $this->tokenCount();
        if ($reason === 'lockout') {
            $attempts = new LoginAttemptManager($this->db, $this->entityFactory);
            for ($i = 0; $i < 20; $i++) {
                $attempts->recordAttempt(self::EMAIL, self::IP, false);
            }
        }

        $result = $authService->attemptLogin(
            self::EMAIL,
            $reason === 'wrong password' ? 'wrong-password' : self::PASSWORD,
            self::IP
        );

        $this->assertFalse($result['success']);
        $this->assertSame($reason === 'lockout', isset($result['lockoutSeconds']));
        $this->assertSame($reason === 'unverified email', isset($result['emailNotVerified']));
        $this->assertSame($session, $_SESSION);
        $this->assertSame($tokenCount, $this->tokenCount());
        $this->assertSame([], $authService->cookies);
    }

    /**
     * @return iterable<string, array{string, bool, bool}>
     */
    public static function failingAttempts(): iterable
    {
        $points = [
            'address warning',
            'account lookup',
            'lockout query',
            'recording a refusal',
            'recording a success',
            'clearing failed attempts',
            'password rehash',
            'storing the token',
            'revoking the earlier token',
            'final log entry',
        ];

        foreach ($points as $point) {
            yield "{$point}, in both" => [$point, true, true];
        }
        yield 'account lookup, in the session' => ['account lookup', true, false];
        yield 'account lookup, in the cookie' => ['account lookup', false, true];
    }

    #[DataProvider('failingAttempts')]
    public function testAnAttemptThatThrowsLeavesNoEarlierLoginBehind(
        string $point,
        bool $inSession,
        bool $inCookie
    ): void {
        $logger = match ($point) {
            'address warning' => $this->loggerFailingOn(
                'Client address is not an IP address or network key; placeholder recorded'
            ),
            'password rehash' => $this->loggerFailingOn('Password hash upgrade failed'),
            'final log entry' => $this->loggerFailingOn('Login successful'),
            default => new NullLogger(),
        };
        $authService = $this->authService($logger);
        $cookie = $this->earlierLogin($authService, $inSession, $inCookie);

        match ($point) {
            'account lookup' => $this->db->query('DROP TABLE users'),
            'lockout query' => $this->db->query('DROP TABLE login_attempts'),
            'recording a refusal', 'recording a success' => $this->refuse('INSERT', 'login_attempts'),
            'clearing failed attempts' => $this->refuseClearingAttempts(),
            'password rehash' => $this->refuseRehash(),
            'storing the token' => $this->refuse('INSERT', 'remember_tokens'),
            'revoking the earlier token' => $this->refuse('DELETE', 'remember_tokens'),
            default => null,
        };

        $this->assertThrows(fn () => $authService->attemptLogin(
            self::EMAIL,
            $point === 'recording a refusal' ? 'wrong-password' : self::PASSWORD,
            $point === 'address warning' ? 'not-an-address' : self::IP,
            $point === 'storing the token'
        ));

        $this->assertNoLogin($authService, $cookie);
        // A token that cannot be revoked is still there, but the browser no longer holds its cookie.
        $this->assertSame($point === 'revoking the earlier token' ? 1 : 0, $this->tokenCount());
    }

    /**
     * @return iterable<string, array{string, bool, bool}>
     */
    public static function failingLogins(): iterable
    {
        foreach (['address warning', 'storing the token', 'revoking the earlier token'] as $point) {
            yield "{$point}, in both" => [$point, true, true];
        }
        yield 'address warning, in the session' => ['address warning', true, false];
        yield 'address warning, in the cookie' => ['address warning', false, true];
    }

    #[DataProvider('failingLogins')]
    public function testADirectLoginThatThrowsLeavesNoEarlierLoginBehind(
        string $point,
        bool $inSession,
        bool $inCookie
    ): void {
        $authService = $this->authService($this->loggerFailingOn(
            'Client address is not an IP address or network key; placeholder recorded'
        ));
        $cookie = $this->earlierLogin($authService, $inSession, $inCookie);
        match ($point) {
            'storing the token' => $this->refuse('INSERT', 'remember_tokens'),
            'revoking the earlier token' => $this->refuse('DELETE', 'remember_tokens'),
            default => null,
        };

        $this->assertThrows(fn () => $authService->login(
            $this->user,
            $point === 'storing the token',
            'Mozilla/5.0',
            $point === 'address warning' ? 'not-an-address' : self::IP
        ));

        $this->assertNoLogin($authService, $cookie);
        $this->assertSame($point === 'revoking the earlier token' ? 1 : 0, $this->tokenCount());
    }

    public function testAFailedLoginIsNotFollowedByARememberMeLoginInTheSameRequest(): void
    {
        $authService = $this->authService($this->loggerFailingOn('Login successful'));
        $this->earlierLogin($authService, false, true);
        $this->refuse('DELETE', 'remember_tokens');

        $this->assertThrows(fn () => $this->logIn($authService, true, false));

        $this->assertFalse($authService->attemptRememberMeLogin('Mozilla/5.0', self::IP));
        $this->assertCount(1, $authService->cookies);
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function logouts(): array
    {
        return ['this device' => [false], 'everywhere' => [true]];
    }

    #[DataProvider('logouts')]
    public function testALogoutThatCannotRevokeStillEndsTheLoginHereAndThrows(bool $everywhere): void
    {
        $authService = $this->authService();
        $cookie = $this->earlierLogin($authService, true, true);
        $this->refuse('DELETE', 'remember_tokens');

        $this->assertThrows(fn () => $authService->logout($everywhere));

        $this->assertNoLogin($authService, $cookie);
        $this->assertSame(1, $this->tokenCount());
    }

    #[DataProvider('logouts')]
    public function testALogoutThatCannotBeLoggedIsStillComplete(bool $everywhere): void
    {
        $authService = $this->authService($this->loggerFailingOn('User logged out'));
        $cookie = $this->earlierLogin($authService, true, true);
        $sessionId = session_id();

        $this->assertThrows(fn () => $authService->logout($everywhere));

        $this->assertNoLogin($authService, $cookie);
        $this->assertSame(0, $this->tokenCount());
        $this->assertNotSame($sessionId, session_id());
    }

    public function testALogoutAfterTheSessionWasClosedWarnsThatItDoesNotLast(): void
    {
        $logger = new RecordingLogger();
        $authService = $this->authService($logger);
        $this->earlierLogin($authService, true, true);
        session_write_close();

        $authService->logout();

        $this->assertSame([self::NOT_ENDED], $logger->messages('warning'));
        $this->assertSame(0, $this->tokenCount());
        session_start();
        $this->assertSame($this->earlier->id, $_SESSION['auth_user_id'], 'The warning would be wrong.');
    }

    public function testThatWarningComesAfterTheTokensAreRevoked(): void
    {
        $authService = $this->authService($this->loggerFailingOn(self::NOT_ENDED));
        $cookie = $this->earlierLogin($authService, true, true);
        session_write_close();

        $this->assertThrows(fn () => $authService->logout());

        $this->assertNoLogin($authService, $cookie);
        $this->assertSame(0, $this->tokenCount());
    }

    public function testALogoutInAnOpenSessionGivesNoWarning(): void
    {
        $logger = new RecordingLogger();
        $authService = $this->authService($logger);
        $this->earlierLogin($authService, true, true);

        $authService->logout();

        $this->assertSame([], $logger->messages('warning'));
    }

    public function testALogoutThatCannotExpireTheCookieStillRevokesItsToken(): void
    {
        $authService = $this->authService();
        $this->earlierLogin($authService, true, true);
        $authService->cookieFailure = new RuntimeException('cookie refused');

        $this->assertThrows(fn () => $authService->logout());

        $this->assertNoSession($authService);
        $this->assertSame(0, $this->tokenCount());
    }

    public function testAFailedLogoutIsNotFollowedByARememberMeLoginInTheSameRequest(): void
    {
        $authService = $this->authService();
        $this->earlierLogin($authService, true, true);
        $this->refuse('DELETE', 'remember_tokens');

        $this->assertThrows(fn () => $authService->logout());

        $this->assertFalse($authService->attemptRememberMeLogin('Mozilla/5.0', self::IP));
        $this->assertCount(1, $authService->cookies);
    }

    #[DataProvider('logouts')]
    public function testALogoutRevokesThePresentedCookieOfAnotherAccount(bool $everywhere): void
    {
        $authService = $this->authService();
        $authService->login($this->user);
        $cookie = $this->earlierLogin($authService, false, true);

        $authService->logout($everywhere);

        $this->assertNoLogin($authService, $cookie);
        $this->assertSame(0, $this->tokenCount());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function endedSessions(): array
    {
        return [
            'timed out' => ['Session expired due to timeout'],
            'account deleted' => ['Session refers to a user that no longer exists'],
            'email not verified' => ['Session ended: email not verified'],
        ];
    }

    #[DataProvider('endedSessions')]
    public function testASessionThatHasEndedIsClearedEvenIfThatCannotBeLogged(string $message): void
    {
        $authService = $this->authService($this->loggerFailingOn($message), requireVerifiedEmail: true);
        $this->authService()->login($this->user);
        $_SESSION['auth_encryption_key'] = str_repeat('k', 32);
        match ($message) {
            'Session expired due to timeout' => $_SESSION['auth_session_created_at'] = time() - 86401,
            'Session refers to a user that no longer exists' => $_SESSION['auth_user_id'] = 999999,
            default => null,
        };

        $this->assertThrows(fn () => $authService->getUser());

        $this->assertNoSession($authService);
    }

    /** With real cookies and headers, which only a process of its own can have sent already. */
    #[DataProvider('callsAfterOutput')]
    public function testEndingALoginAfterOutputHasStartedGivesNoWarning(string $call): void
    {
        $script = sprintf(
            <<<'PHP'
                require %s;
                set_error_handler(static function (int $level, string $message): bool {
                    echo " [{$message}]";

                    return true;
                });
                $db = createTestDatabase();
                seedTestDatabase($db);
                $factory = new CrisperCode\EntityFactory($db);
                $tokens = new CrisperCode\EntityManager\RememberTokenManager($db, $factory);
                $issued = $tokens->createToken(1);
                $_COOKIE['remember_me'] = $tokens::formatCookieValue($issued['series'], $issued['token']);
                $auth = new CrisperCode\Service\AuthService(
                    $factory,
                    new CrisperCode\EntityManager\LoginAttemptManager($db, $factory),
                    $tokens,
                    new Psr\Log\NullLogger()
                );
                $_SESSION['auth_user_id'] = 1;
                echo 'output';
                while (ob_get_level() > 0) {
                    ob_end_flush();
                }
                flush();
                echo headers_sent() ? ' started,' : ' held back,';
                %s
                echo ' tokens: ', $db->queryFirstField('SELECT COUNT(*) FROM remember_tokens');
                echo ', session: ', json_encode($_SESSION);
                PHP,
            var_export(dirname(__DIR__) . '/bootstrap.php', true),
            $call
        );

        exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($script) . ' 2>&1', $output, $exitCode);

        $this->assertSame('output started, tokens: 0, session: []', implode("\n", $output));
        $this->assertSame(0, $exitCode);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function callsAfterOutput(): array
    {
        return [
            'logout()' => ['$auth->logout();'],
            'a login that fails' => [
                '$db->query("DROP TABLE login_attempts");'
                . 'try { $auth->attemptLogin("a@example.com", "x", "203.0.113.1"); } catch (Throwable) {}',
            ],
        ];
    }

    private function authService(
        ?LoggerInterface $logger = null,
        ?RememberTokenManager $tokens = null,
        bool $requireVerifiedEmail = false
    ): CookieRecordingAuthService {
        return new CookieRecordingAuthService(
            $this->entityFactory,
            new LoginAttemptManager($this->db, $this->entityFactory),
            $tokens ?? $this->tokens,
            $logger ?? new NullLogger(),
            $requireVerifiedEmail
        );
    }

    /**
     * Puts a remembered login of the earlier account where it is asked for, as an earlier request left it.
     *
     * @return string|null The cookie the browser holds.
     */
    private function earlierLogin(CookieRecordingAuthService $authService, bool $inSession, bool $inCookie): ?string
    {
        $issued = $this->tokens->createToken($this->earlier->id, 'Mozilla/5.0', self::IP, str_repeat('k', 32));
        if ($inSession) {
            $_SESSION['auth_user_id'] = $this->earlier->id;
            $_SESSION['auth_session_created_at'] = time();
            $_SESSION['auth_remember_series'] = $issued['series'];
            $_SESSION['auth_encryption_key'] = str_repeat('k', 32);
            $this->assertSame($this->earlier->id, $authService->getUser()?->id);
        }
        if (!$inCookie) {
            return null;
        }

        return $_COOKIE[RememberTokenManager::COOKIE_NAME]
            = RememberTokenManager::formatCookieValue($issued['series'], $issued['token']);
    }

    private function logIn(CookieRecordingAuthService $authService, bool $withPassword, bool $rememberMe): void
    {
        if ($withPassword) {
            $this->assertTrue(
                $authService->attemptLogin(self::EMAIL, self::PASSWORD, self::IP, $rememberMe)['success']
            );

            return;
        }

        $authService->login($this->user, $rememberMe, 'Mozilla/5.0', self::IP);
    }

    /** What the browser holds after the response: it takes the last cookie sent under a name. */
    private function browserCookieAfter(CookieRecordingAuthService $authService, ?string $before): ?string
    {
        if ($authService->cookies === []) {
            return $before;
        }

        $last = $authService->cookies[array_key_last($authService->cookies)];

        return $last['expires'] > time() ? $last['value'] : null;
    }

    private function assertNoLogin(CookieRecordingAuthService $authService, ?string $cookieBefore): void
    {
        $this->assertNoSession($authService);
        $this->assertNull(
            $this->browserCookieAfter($authService, $cookieBefore),
            'The next request would be logged in from the cookie.'
        );
    }

    private function assertNoSession(CookieRecordingAuthService $authService): void
    {
        $this->assertSame([], array_intersect(self::AUTH_KEYS, array_keys($_SESSION)));
        $this->assertFalse($authService->isLoggedIn());

        // What the next request on this session would see.
        $authService->resetState();
        $this->assertNull($authService->getUser());
    }

    /**
     * @param Closure(): mixed $call
     */
    private function assertThrows(Closure $call): void
    {
        $thrown = null;
        try {
            $call();
        } catch (\Throwable $e) {
            $thrown = $e;
        }

        $this->assertNotNull($thrown, 'The call was expected to throw.');
        $this->assertNotInstanceOf(\PHPUnit\Framework\Exception::class, $thrown, $thrown->getMessage());
    }

    private function refuse(string $operation, string $table): void
    {
        $this->db->query(
            "CREATE TRIGGER refuse_{$table} BEFORE {$operation} ON {$table} "
            . "BEGIN SELECT RAISE(ABORT, 'refused'); END"
        );
    }

    private function refuseClearingAttempts(): void
    {
        (new LoginAttemptManager($this->db, $this->entityFactory))->recordAttempt(self::EMAIL, self::IP, false);
        $this->refuse('DELETE', 'login_attempts');
    }

    private function refuseRehash(): void
    {
        $this->user->passwordHash = password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 10]);
        $this->user->save();
        $this->refuse('UPDATE', 'users');
    }

    private function loggerFailingOn(string $failingMessage): LoggerInterface
    {
        return new class ($failingMessage) extends AbstractLogger {
            public function __construct(private readonly string $failingMessage)
            {
            }

            /**
             * @param array<array-key, mixed> $context
             */
            public function log($level, string|\Stringable $message, array $context = []): void
            {
                if ((string) $message === $this->failingMessage) {
                    throw new RuntimeException('log failed');
                }
            }
        };
    }

    private function tokenCount(): int
    {
        return (int) $this->db->queryFirstField('SELECT COUNT(*) FROM remember_tokens');
    }
}
