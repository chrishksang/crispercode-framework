<?php

declare(strict_types=1);

namespace Tests\CrisperCode\Service;

use CrisperCode\Entity\User;
use CrisperCode\EntityFactory;
use CrisperCode\EntityManager\LoginAttemptManager;
use CrisperCode\EntityManager\RememberTokenManager;
use CrisperCode\Service\AuthService;
use CrisperCode\Testing\MultiRequestHarness;
use MeekroDB;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use Slim\Factory\AppFactory;
use Slim\Psr7\Response;
use TestDataFactory;
use Tests\CrisperCode\Fixtures\CookieRecordingAuthService;

/**
 * What a login leaves behind when it throws part-way, on real SQLite: the
 * failures are forced in the database or the logger, not in a mock of the
 * code under test.
 */
class AuthServiceLoginFailureTest extends TestCase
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

    private MeekroDB $db;
    private EntityFactory $entityFactory;
    private User $user;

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
            'password_hash' => password_hash(self::PASSWORD, PASSWORD_DEFAULT),
        ]);
    }

    protected function tearDown(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }

        unset($_COOKIE[RememberTokenManager::COOKIE_NAME]);
    }

    public function testAttemptLoginLeavesNoAuthenticatedSessionWhenTheTokenCannotBeStored(): void
    {
        $authService = $this->authService();
        $_SESSION['csrf'] = ['kept' => 'value'];
        $this->db->query('DROP TABLE remember_tokens');

        try {
            $authService->attemptLogin(self::EMAIL, self::PASSWORD, self::IP, true, 'Mozilla/5.0');
            $this->fail('The login was expected to throw.');
        } catch (\Throwable) {
            // Expected: the insert has no table to go to.
        }

        $this->assertNoAuthenticatedSession($authService);
        $this->assertSame([], $authService->cookies);
        $this->assertSame(['kept' => 'value'], $_SESSION['csrf']);
    }

    public function testLoginLeavesNoAuthenticatedSessionWhenTheTokenCannotBeStored(): void
    {
        $authService = $this->authService();
        $this->db->query('DROP TABLE remember_tokens');

        try {
            $authService->login($this->user, true, 'Mozilla/5.0', self::IP);
            $this->fail('The login was expected to throw.');
        } catch (\Throwable) {
            // Expected: the insert has no table to go to.
        }

        $this->assertNoAuthenticatedSession($authService);
        $this->assertSame([], $authService->cookies);
    }

    public function testAttemptLoginLeavesNothingBehindWhenItThrowsAfterTheTokenIsStored(): void
    {
        $authService = $this->authService($this->loggerFailingOn('Login successful'));

        try {
            $authService->attemptLogin(self::EMAIL, self::PASSWORD, self::IP, true, 'Mozilla/5.0');
            $this->fail('The login was expected to throw.');
        } catch (RuntimeException $e) {
            $this->assertSame('log failed', $e->getMessage());
        }

        $this->assertNoAuthenticatedSession($authService);
        $this->assertSame([], $authService->cookies);
        $this->assertSame(0, $this->tokenCount(), 'The token no cookie was sent for must not stay usable.');
    }

    public function testSuccessfulLoginStillSendsTheCookieForTheStoredToken(): void
    {
        $authService = $this->authService();

        $result = $authService->attemptLogin(self::EMAIL, self::PASSWORD, self::IP, true, 'Mozilla/5.0');

        $this->assertTrue($result['success']);
        $this->assertTrue($authService->isLoggedIn());
        $this->assertCount(1, $authService->cookies);

        $parsed = RememberTokenManager::parseCookieValue($authService->cookies[0]['value']);
        $this->assertNotNull($parsed);
        $this->assertSame($authService->getCurrentSessionSeries(), $parsed['series']);
        $this->assertSame(
            RememberTokenManager::hashToken($parsed['token']),
            $this->db->queryFirstField('SELECT token_hash FROM remember_tokens WHERE series = %s', $parsed['series'])
        );
        $this->assertSame(32, strlen((string) $authService->getEncryptionKey()));
    }

    public function testASecondRequestWithTheSessionOfAFailedLoginIsNotAuthenticated(): void
    {
        $_SESSION = [];
        $app = AppFactory::create();
        $newAuthService = fn (): AuthService => $this->authService();

        $app->post('/login', function (ServerRequestInterface $request) use ($newAuthService): ResponseInterface {
            $newAuthService()->attemptLogin(self::EMAIL, self::PASSWORD, self::IP, true, 'Mozilla/5.0');

            return new Response();
        });
        $app->get('/me', function (ServerRequestInterface $request) use ($newAuthService): ResponseInterface {
            $response = new Response();
            $response->getBody()->write($newAuthService()->isLoggedIn() ? 'user' : 'anonymous');

            return $response;
        });

        $harness = new MultiRequestHarness($app);
        $this->db->query('DROP TABLE remember_tokens');

        try {
            try {
                $harness->post('/login');
                $this->fail('The login was expected to throw.');
            } catch (\Throwable $e) {
                $this->assertNotInstanceOf(\PHPUnit\Framework\AssertionFailedError::class, $e);
            }

            $sessionId = (string) $harness->lastSessionId();
            $this->assertSame([], array_intersect(self::AUTH_KEYS, array_keys($harness->sessionData($sessionId))));
            $this->assertSame('anonymous', (string) $harness->get('/me', $sessionId)->getBody());
        } finally {
            $harness->close();
            unset($_SESSION);
        }
    }

    public function testRememberMeLoginSendsTheRotatedCookieEvenWhenLoadingTheUserThrows(): void
    {
        $manager = new RememberTokenManager($this->db, $this->entityFactory);
        $issued = $manager->createToken($this->user->id, 'Mozilla/5.0', self::IP);
        $_COOKIE[RememberTokenManager::COOKIE_NAME] = RememberTokenManager::formatCookieValue(
            $issued['series'],
            $issued['token']
        );

        $failingFactory = $this->createMock(EntityFactory::class);
        $failingFactory->method('findById')->willThrowException(new RuntimeException('database went away'));

        $authService = new CookieRecordingAuthService(
            $failingFactory,
            new LoginAttemptManager($this->db, $this->entityFactory),
            $manager,
            new NullLogger()
        );

        try {
            $authService->attemptRememberMeLogin('Mozilla/5.0', self::IP);
            $this->fail('The remember-me login was expected to throw.');
        } catch (RuntimeException $e) {
            $this->assertSame('database went away', $e->getMessage());
        }

        $this->assertArrayNotHasKey('auth_user_id', $_SESSION);
        $this->assertCount(1, $authService->cookies, 'The browser must be given the token the database now holds.');

        $parsed = RememberTokenManager::parseCookieValue($authService->cookies[0]['value']);
        $this->assertNotNull($parsed);
        $this->assertNotSame($issued['token'], $parsed['token']);
        $this->assertNotNull($manager->validateAndRotateToken($parsed['series'], $parsed['token']));
        $this->assertSame(1, $this->tokenCount());
    }

    private function authService(?LoggerInterface $logger = null): CookieRecordingAuthService
    {
        return new CookieRecordingAuthService(
            $this->entityFactory,
            new LoginAttemptManager($this->db, $this->entityFactory),
            new RememberTokenManager($this->db, $this->entityFactory),
            $logger ?? new NullLogger()
        );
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

    private function assertNoAuthenticatedSession(AuthService $authService): void
    {
        $this->assertSame([], array_intersect(self::AUTH_KEYS, array_keys($_SESSION)));
        $this->assertFalse($authService->isLoggedIn());
        $this->assertNull($authService->getEncryptionKey());

        // What the next request, with a fresh service on the same session, would see.
        $authService->resetState();
        $this->assertNull($authService->getUser());
    }

    private function tokenCount(): int
    {
        return (int) $this->db->queryFirstField('SELECT COUNT(*) FROM remember_tokens');
    }
}
