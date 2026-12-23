<?php

declare(strict_types=1);

namespace Tests\CrisperCode\Service;

use CrisperCode\EntityFactory;
use CrisperCode\EntityManager\LoginAttemptManager;
use CrisperCode\EntityManager\RememberTokenManager;
use CrisperCode\Service\AuthService;
use MeekroDB;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use TestDataFactory;

/**
 * Login rate limiting through AuthService::attemptLogin, with a real
 * LoginAttemptManager on SQLite: the lockout depends on what a successful
 * login clears, which a mocked manager cannot show.
 */
class AuthServiceLoginRateLimitTest extends TestCase
{
    private const EMAIL_A = 'first@example.com';
    private const EMAIL_B = 'second@example.com';
    private const PASSWORD_A = 'first-password';
    private const PASSWORD_B = 'second-password';
    private const IP_A = '203.0.113.10';
    private const IP_B = '198.51.100.20';

    private MeekroDB $db;
    private AuthService $authService;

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

        $entityFactory = new EntityFactory($this->db);

        $this->authService = new AuthService(
            $entityFactory,
            new LoginAttemptManager($this->db, $entityFactory),
            new RememberTokenManager($this->db, $entityFactory),
            new NullLogger()
        );

        $this->createUser(self::EMAIL_A, self::PASSWORD_A);
        $this->createUser(self::EMAIL_B, self::PASSWORD_B);
    }

    protected function tearDown(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
    }

    public function testSuccessfulLoginsToAnotherAccountFromTheSameIpDoNotResetAnAccountsLockout(): void
    {
        $failuresAccepted = 0;
        $attemptsBlocked = 0;

        for ($round = 0; $round < 3; $round++) {
            for ($i = 0; $i < 4; $i++) {
                $result = $this->authService->attemptLogin(self::EMAIL_A, 'wrong-password', self::IP_A);
                $this->assertFalse($result['success']);
                isset($result['lockoutSeconds']) ? $attemptsBlocked++ : $failuresAccepted++;
            }

            // Another account's correct login from the same IP. It may itself be refused once the
            // IP is locked out; either way it must not reset the first account's failure count.
            $this->authService->attemptLogin(self::EMAIL_B, self::PASSWORD_B, self::IP_A);
            $this->authService->logout();
        }

        $this->assertSame(5, $failuresAccepted);
        $this->assertSame(7, $attemptsBlocked);
        $this->assertGreaterThan(0, $this->authService->getLockoutSeconds(self::EMAIL_A, self::IP_A));
    }

    public function testSuccessfulLoginForOneEmailLeavesAnotherEmailsFailuresFromTheSameIp(): void
    {
        for ($i = 0; $i < 4; $i++) {
            $this->authService->attemptLogin(self::EMAIL_A, 'wrong-password', self::IP_A);
        }

        $result = $this->authService->attemptLogin(self::EMAIL_B, self::PASSWORD_B, self::IP_A);
        $this->assertTrue($result['success']);

        $this->assertSame(4, $this->failureCount(self::EMAIL_A));
    }

    public function testMistypingThenSucceedingThenMistypingAgainDoesNotLockTheUser(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->authService->attemptLogin(self::EMAIL_A, 'typo', self::IP_A);
        }
        $this->assertTrue(
            $this->authService->attemptLogin(self::EMAIL_A, self::PASSWORD_A, self::IP_A)['success']
        );
        $this->authService->logout();
        for ($i = 0; $i < 3; $i++) {
            $this->authService->attemptLogin(self::EMAIL_A, 'typo', self::IP_A);
        }

        $this->assertSame(0, $this->authService->getLockoutSeconds(self::EMAIL_A, self::IP_A));
        $this->assertTrue(
            $this->authService->attemptLogin(self::EMAIL_A, self::PASSWORD_A, self::IP_A)['success']
        );
    }

    public function testFailuresForAnUnknownEmailCountLikeThoseForAKnownOne(): void
    {
        $unknown = 'nobody@example.com';

        for ($i = 0; $i < 5; $i++) {
            $result = $this->authService->attemptLogin($unknown, 'wrong-password', self::IP_A);
            $this->assertSame('Invalid email or password.', $result['error'] ?? null);
        }

        $this->assertSame(5, $this->failureCount($unknown));

        $blocked = $this->authService->attemptLogin($unknown, 'wrong-password', self::IP_A);
        $this->assertGreaterThan(0, $blocked['lockoutSeconds'] ?? 0);
        // The response to a blocked attempt is the same whether or not the account exists.
        $this->assertSame(5, $this->failureCount($unknown));
    }

    /**
     * Assumes LoginAttemptManager::EMAIL_SCOPE_MULTIPLIER is above 1. At 1, enough failures to lock
     * out one IP also lock the email everywhere, and this test is the one to turn around.
     */
    public function testLockedOutIpDoesNotLockTheAccountOwnerOutElsewhere(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->authService->attemptLogin(self::EMAIL_A, 'wrong-password', self::IP_A);
        }

        $this->assertGreaterThan(0, $this->authService->getLockoutSeconds(self::EMAIL_A, self::IP_A));

        $result = $this->authService->attemptLogin(self::EMAIL_A, self::PASSWORD_A, self::IP_B);
        $this->assertTrue($result['success']);
    }

    private function createUser(string $email, string $password): void
    {
        TestDataFactory::createUser($this->db, [
            'email' => $email,
            // Minimum cost: these tests verify many passwords and are not about hashing strength.
            'password_hash' => password_hash($password, PASSWORD_BCRYPT, ['cost' => 4]),
        ]);
    }

    private function failureCount(string $email): int
    {
        return (int) $this->db->queryFirstField(
            'SELECT COUNT(*) FROM login_attempts WHERE email = %s AND successful = 0',
            $email
        );
    }
}
