<?php

declare(strict_types=1);

namespace Tests\CrisperCode\Service;

use CrisperCode\Entity\User;
use CrisperCode\EntityFactory;
use CrisperCode\EntityManager\LoginAttemptManager;
use CrisperCode\EntityManager\RememberTokenManager;
use CrisperCode\Service\AuthService;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Tests for AuthService.
 */
class AuthServiceTest extends TestCase
{
    private AuthService $authService;
    private EntityFactory&MockObject $entityFactoryMock;
    private LoginAttemptManager&MockObject $loginAttemptManagerMock;
    private RememberTokenManager&MockObject $rememberTokenManagerMock;
    private LoggerInterface&MockObject $loggerMock;

    protected function setUp(): void
    {
        parent::setUp();

        // Clear any existing session data
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }

        $this->entityFactoryMock = $this->createMock(EntityFactory::class);
        $this->loginAttemptManagerMock = $this->createMock(LoginAttemptManager::class);
        $this->rememberTokenManagerMock = $this->createMock(RememberTokenManager::class);
        $this->loggerMock = $this->createMock(LoggerInterface::class);

        $this->authService = new AuthService(
            $this->entityFactoryMock,
            $this->loginAttemptManagerMock,
            $this->rememberTokenManagerMock,
            $this->loggerMock
        );
    }

    protected function tearDown(): void
    {
        // Clean up session after each test
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }

        unset($_COOKIE[RememberTokenManager::COOKIE_NAME]);

        parent::tearDown();
    }

    public function testHashPasswordReturnsHashedString(): void
    {
        $password = 'testpassword123';

        $hash = $this->authService->hashPassword($password);

        $this->assertNotSame($password, $hash);
        $this->assertNotEmpty($hash);
        $this->assertTrue(strlen($hash) > 20);
    }

    public function testVerifyPasswordReturnsTrueForMatchingPassword(): void
    {
        $password = 'testpassword123';
        $hash = $this->authService->hashPassword($password);

        $this->assertTrue($this->authService->verifyPassword($password, $hash));
    }

    public function testVerifyPasswordReturnsFalseForWrongPassword(): void
    {
        $password = 'testpassword123';
        $wrongPassword = 'wrongpassword456';
        $hash = $this->authService->hashPassword($password);

        $this->assertFalse($this->authService->verifyPassword($wrongPassword, $hash));
    }

    public function testIsLoggedInReturnsFalseWhenNotLoggedIn(): void
    {
        $this->assertFalse($this->authService->isLoggedIn());
    }

    public function testIsLoggedInReturnsTrueAfterLogin(): void
    {
        $userMock = $this->createMock(User::class);
        $userMock->id = 42;

        $this->authService->login($userMock);

        $this->assertTrue($this->authService->isLoggedIn());
    }

    public function testLogoutClearsSession(): void
    {
        $userMock = $this->createMock(User::class);
        $userMock->id = 42;

        $this->authService->login($userMock);
        $this->assertTrue($this->authService->isLoggedIn());

        $this->authService->logout();

        $this->assertFalse($this->authService->isLoggedIn());
    }

    public function testGetUserReturnsNullWhenNotLoggedIn(): void
    {
        $this->assertNull($this->authService->getUser());
    }

    public function testGetUserReturnsUserAfterLogin(): void
    {
        $userMock = $this->createMock(User::class);
        $userMock->id = 42;

        $this->authService->login($userMock);

        $user = $this->authService->getUser();

        $this->assertNotNull($user);
        $this->assertSame($userMock, $user);
    }

    public function testFindUserByEmailDelegatesToEntityFactory(): void
    {
        $email = 'test@example.com';
        $userMock = $this->createMock(User::class);

        $this->entityFactoryMock->expects($this->once())
            ->method('findOneBy')
            ->with(User::class, ['email' => $email])
            ->willReturn($userMock);

        $result = $this->authService->findUserByEmail($email);

        $this->assertSame($userMock, $result);
    }

    public function testFindUserByEmailReturnsNullWhenNotFound(): void
    {
        $email = 'nonexistent@example.com';

        $this->entityFactoryMock->expects($this->once())
            ->method('findOneBy')
            ->with(User::class, ['email' => $email])
            ->willReturn(null);

        $result = $this->authService->findUserByEmail($email);

        $this->assertNull($result);
    }

    public function testDifferentPasswordsProduceDifferentHashes(): void
    {
        $hash1 = $this->authService->hashPassword('password1');
        $hash2 = $this->authService->hashPassword('password2');

        $this->assertNotSame($hash1, $hash2);
    }

    public function testSamePasswordProducesDifferentHashes(): void
    {
        // Due to salt, same password should produce different hashes
        $password = 'samepassword';
        $hash1 = $this->authService->hashPassword($password);
        $hash2 = $this->authService->hashPassword($password);

        $this->assertNotSame($hash1, $hash2);

        // But both should verify correctly
        $this->assertTrue($this->authService->verifyPassword($password, $hash1));
        $this->assertTrue($this->authService->verifyPassword($password, $hash2));
    }

    public function testAttemptLoginReturnsLockoutWhenRateLimited(): void
    {
        $email = 'test@example.com';
        $ip = '127.0.0.1';

        $this->loginAttemptManagerMock->expects($this->once())
            ->method('getLockoutSecondsRemaining')
            ->with($email, $ip)
            ->willReturn(120);

        $this->loggerMock->expects($this->once())
            ->method('warning')
            ->with('Login blocked due to rate limiting', $this->anything());

        $result = $this->authService->attemptLogin($email, 'password', $ip);

        $this->assertFalse($result['success']);
        $this->assertEquals(120, $result['lockoutSeconds']);
    }

    public function testAttemptLoginRecordsFailedAttempt(): void
    {
        $email = 'test@example.com';
        $ip = '127.0.0.1';

        $this->loginAttemptManagerMock->expects($this->once())
            ->method('getLockoutSecondsRemaining')
            ->willReturn(0);

        $this->entityFactoryMock->expects($this->once())
            ->method('findOneBy')
            ->willReturn(null);

        $this->loginAttemptManagerMock->expects($this->once())
            ->method('recordAttempt')
            ->with($email, $ip, false);

        $result = $this->authService->attemptLogin($email, 'password', $ip);

        $this->assertFalse($result['success']);
        $this->assertEquals('Invalid email or password.', $result['error']);
    }

    public function testAttemptLoginSuccessfulClearsFailedAttempts(): void
    {
        $email = 'test@example.com';
        $ip = '127.0.0.1';
        $password = 'correctpassword';

        $userMock = $this->createMock(User::class);
        $userMock->id = 1;
        $userMock->passwordHash = password_hash($password, PASSWORD_DEFAULT);
        $userMock->email = $email;

        $this->loginAttemptManagerMock->expects($this->once())
            ->method('getLockoutSecondsRemaining')
            ->willReturn(0);

        $this->entityFactoryMock->expects($this->once())
            ->method('findOneBy')
            ->willReturn($userMock);

        // Should record successful attempt AND clear failed attempts
        $this->loginAttemptManagerMock->expects($this->once())
            ->method('recordAttempt')
            ->with($email, $ip, true);

        $this->loginAttemptManagerMock->expects($this->once())
            ->method('clearFailedAttempts')
            ->with($email, $ip);

        $result = $this->authService->attemptLogin($email, $password, $ip);

        $this->assertTrue($result['success']);
        $this->assertSame($userMock, $result['user']);
    }

    public function testLogoutEverywhereRevokesAllTokens(): void
    {
        $userMock = $this->createMock(User::class);
        $userMock->id = 42;

        $this->authService->login($userMock);

        $this->rememberTokenManagerMock->expects($this->once())
            ->method('revokeAllForUser')
            ->with(42);

        $this->authService->logout(true);
    }

    public function testAttemptLoginStoresEncryptionKeyInSession(): void
    {
        $email = 'test@example.com';
        $ip = '127.0.0.1';
        $password = 'correctpassword';

        $userMock = $this->createMock(User::class);
        $userMock->id = 42;
        $userMock->passwordHash = password_hash($password, PASSWORD_DEFAULT);
        $userMock->email = $email;

        $this->loginAttemptManagerMock->expects($this->once())
            ->method('getLockoutSecondsRemaining')
            ->willReturn(0);

        $this->entityFactoryMock->expects($this->once())
            ->method('findOneBy')
            ->willReturn($userMock);

        $this->loginAttemptManagerMock->expects($this->once())
            ->method('recordAttempt');

        $this->loginAttemptManagerMock->expects($this->once())
            ->method('clearFailedAttempts');

        $result = $this->authService->attemptLogin($email, $password, $ip);

        $this->assertTrue($result['success']);

        // The encryption key should be set in the session after successful login
        $encryptionKey = $this->authService->getEncryptionKey();
        $this->assertNotNull($encryptionKey, 'Encryption key should be stored in session after attemptLogin');
        $this->assertSame(32, strlen($encryptionKey), 'Encryption key should be 32 bytes');
    }

    public function testLoginWithRememberMePassesEncryptionKeyToTokenManager(): void
    {
        $userMock = $this->createMock(User::class);
        $userMock->id = 42;

        // Pre-set an encryption key in the session (as if from a successful login)
        $_SESSION['auth_encryption_key'] = 'test-encryption-key-123456789012';

        $this->rememberTokenManagerMock->expects($this->once())
            ->method('createToken')
            ->with(
                42,
                'Mozilla/5.0',
                '127.0.0.1',
                'test-encryption-key-123456789012'
            )
            ->willReturn([
                'series' => 'test-series',
                'token' => 'test-token',
                'expires' => time() + 86400,
            ]);

        $this->authService->login($userMock, true, 'Mozilla/5.0', '127.0.0.1');

        $this->assertTrue($this->authService->isLoggedIn());
    }

    public function testAttemptRememberMeLoginRestoresEncryptionKey(): void
    {
        $series = str_repeat('a', 64);
        $token = 'test-token';
        $encryptionKey = 'restored-encryption-key-12345678';
        $cookieValue = base64_encode($series . ':' . $token);

        $_COOKIE[RememberTokenManager::COOKIE_NAME] = $cookieValue;

        $userMock = $this->createMock(User::class);
        $userMock->id = 42;

        $this->rememberTokenManagerMock->expects($this->once())
            ->method('validateAndRotateToken')
            ->with($series, $token, null, null)
            ->willReturn([
                'userId' => 42,
                'newToken' => 'new-token',
                'encryptionKey' => $encryptionKey,
            ]);

        $this->entityFactoryMock->expects($this->once())
            ->method('findById')
            ->with(User::class, 42)
            ->willReturn($userMock);

        $result = $this->authService->attemptRememberMeLogin();

        $this->assertTrue($result);
        $this->assertTrue($this->authService->isLoggedIn());

        // Verify encryption key was restored to session
        $restoredKey = $this->authService->getEncryptionKey();
        $this->assertEquals($encryptionKey, $restoredKey);
    }

    public function testAttemptRememberMeLoginWithNullEncryptionKey(): void
    {
        $series = str_repeat('a', 64);
        $token = 'test-token';
        $cookieValue = base64_encode($series . ':' . $token);

        $_COOKIE[RememberTokenManager::COOKIE_NAME] = $cookieValue;

        $userMock = $this->createMock(User::class);
        $userMock->id = 42;

        $this->rememberTokenManagerMock->expects($this->once())
            ->method('validateAndRotateToken')
            ->with($series, $token, null, null)
            ->willReturn([
                'userId' => 42,
                'newToken' => 'new-token',
                'encryptionKey' => null,
            ]);

        $this->entityFactoryMock->expects($this->once())
            ->method('findById')
            ->with(User::class, 42)
            ->willReturn($userMock);

        $result = $this->authService->attemptRememberMeLogin();

        $this->assertTrue($result);
        $this->assertTrue($this->authService->isLoggedIn());

        // Verify encryption key is not set in session
        $restoredKey = $this->authService->getEncryptionKey();
        $this->assertNull($restoredKey);
    }

    public function testLogoutClearsEncryptionKeyAndAllSessionDataExceptPreservedKeys(): void
    {
        $userMock = $this->createMock(User::class);
        $userMock->id = 42;

        $this->authService->login($userMock);
        $_SESSION['auth_encryption_key'] = 'test-encryption-key-123456789012';
        $_SESSION['auth_remember_series'] = 'test-series';
        $_SESSION['intended_url'] = '/somewhere';
        $_SESSION['app_specific'] = ['anything'];
        $_SESSION['csrf'] = ['csrf_name' => 'csrf_value'];

        $this->authService->logout();

        $this->assertNull($this->authService->getEncryptionKey());
        $this->assertNull($this->authService->getCurrentSessionSeries());
        $this->assertFalse($this->authService->isLoggedIn());
        $this->assertSame(['csrf' => ['csrf_name' => 'csrf_value']], $_SESSION);
    }

    public function testLogoutKeepsCsrfStorageReferenceAttached(): void
    {
        $userMock = $this->createMock(User::class);
        $userMock->id = 42;

        $this->authService->login($userMock);
        $_SESSION['auth_encryption_key'] = 'test-encryption-key-123456789012';

        // slim/csrf's Guard binds its storage to $_SESSION['csrf'] by reference in the same way.
        $_SESSION['csrf'] = ['before' => 'logout'];
        $storage = &$_SESSION['csrf'];

        $this->authService->logout();

        $storage['after'] = 'logout';

        $this->assertSame(['before' => 'logout', 'after' => 'logout'], $_SESSION['csrf']);
        $this->assertArrayNotHasKey('auth_encryption_key', $_SESSION);
    }

    public function testLogoutRegeneratesSessionId(): void
    {
        $userMock = $this->createMock(User::class);
        $userMock->id = 42;

        $this->authService->login($userMock);
        $sessionId = session_id();

        $this->authService->logout();

        $this->assertSame(PHP_SESSION_ACTIVE, session_status());
        $this->assertNotSame($sessionId, session_id());
    }

    public function testSessionTimeoutClearsEncryptionKeyAndSeries(): void
    {
        $_SESSION['auth_user_id'] = 42;
        $_SESSION['auth_session_created_at'] = time() - 86401;
        $_SESSION['auth_remember_series'] = 'test-series';
        $_SESSION['auth_encryption_key'] = 'test-encryption-key-123456789012';
        $_SESSION['intended_url'] = '/somewhere';
        $_SESSION['csrf'] = ['csrf_name' => 'csrf_value'];

        $this->entityFactoryMock->expects($this->never())->method('findById');

        $this->assertNull($this->authService->getUser());

        $this->assertNull($this->authService->getEncryptionKey());
        $this->assertNull($this->authService->getCurrentSessionSeries());
        $this->assertSame(['csrf' => ['csrf_name' => 'csrf_value']], $_SESSION);
    }

    public function testSessionTimeoutRegeneratesSessionId(): void
    {
        $_SESSION['auth_user_id'] = 42;
        $_SESSION['auth_session_created_at'] = time() - 86401;
        $sessionId = session_id();

        $this->assertNull($this->authService->getUser());

        $this->assertSame(PHP_SESSION_ACTIVE, session_status());
        $this->assertNotSame($sessionId, session_id());
    }

    public function testSessionForMissingUserIsCleared(): void
    {
        $_SESSION['auth_user_id'] = 42;
        $_SESSION['auth_session_created_at'] = time();
        $_SESSION['auth_remember_series'] = 'test-series';
        $_SESSION['auth_encryption_key'] = 'test-encryption-key-123456789012';
        $_SESSION['intended_url'] = '/somewhere';
        $_SESSION['csrf'] = ['csrf_name' => 'csrf_value'];

        $this->entityFactoryMock->expects($this->once())
            ->method('findById')
            ->with(User::class, 42)
            ->willReturn(null);

        $this->assertNull($this->authService->getUser());

        $this->assertFalse($this->authService->isLoggedIn());
        $this->assertNull($this->authService->getEncryptionKey());
        $this->assertNull($this->authService->getCurrentSessionSeries());
        $this->assertSame(['csrf' => ['csrf_name' => 'csrf_value']], $_SESSION);
    }

    public function testSessionForMissingUserRegeneratesSessionId(): void
    {
        $_SESSION['auth_user_id'] = 42;
        $_SESSION['auth_session_created_at'] = time();
        $sessionId = session_id();

        $this->entityFactoryMock->method('findById')->willReturn(null);

        $this->assertNull($this->authService->getUser());

        $this->assertSame(PHP_SESSION_ACTIVE, session_status());
        $this->assertNotSame($sessionId, session_id());
    }

    public function testAttemptRememberMeLoginWithoutStoredKeyDropsStaleSessionKey(): void
    {
        $cookieValue = base64_encode(str_repeat('a', 64) . ':test-token');
        $_COOKIE[RememberTokenManager::COOKIE_NAME] = $cookieValue;

        // A key left behind in this session by a previous login.
        $_SESSION['auth_encryption_key'] = 'stale-encryption-key-12345678901';

        $userMock = $this->createMock(User::class);
        $userMock->id = 42;

        $this->rememberTokenManagerMock->expects($this->once())
            ->method('validateAndRotateToken')
            ->willReturn([
                'userId' => 42,
                'newToken' => 'new-token',
                'encryptionKey' => null,
            ]);

        $this->entityFactoryMock->expects($this->once())
            ->method('findById')
            ->with(User::class, 42)
            ->willReturn($userMock);

        $this->assertTrue($this->authService->attemptRememberMeLogin());
        $this->assertTrue($this->authService->isLoggedIn());
        $this->assertNull($this->authService->getEncryptionKey());
    }

    public function testUnknownEmailIsVerifiedAgainstValidDefaultCostHash(): void
    {
        $this->entityFactoryMock->method('findOneBy')->willReturn(null);

        $hash = $this->captureVerifiedHash();

        $this->assertDummyHashMatchesPasswordDefault($hash);
    }

    public function testUserWithoutPasswordIsVerifiedAgainstValidDefaultCostHash(): void
    {
        $userMock = $this->createMock(User::class);
        $userMock->id = 42;
        $userMock->passwordHash = null;
        $userMock->email = 'legacy@example.com';

        $this->entityFactoryMock->method('findOneBy')->willReturn($userMock);

        $hash = $this->captureVerifiedHash();

        $this->assertDummyHashMatchesPasswordDefault($hash);
    }

    public function testAttemptLoginUpgradesStoredHashBelowDefaultCost(): void
    {
        $password = 'correctpassword';
        $db = createTestDatabase();
        seedTestDatabase($db);
        $user = \TestDataFactory::createUser($db, [
            'email' => 'legacy@example.com',
            'password_hash' => password_hash($password, PASSWORD_BCRYPT, ['cost' => 10]),
        ]);

        $this->entityFactoryMock->method('findOneBy')->willReturn($user);

        $result = $this->authService->attemptLogin('legacy@example.com', $password, '127.0.0.1');

        $this->assertTrue($result['success']);

        $storedHash = $db->queryFirstField('SELECT password_hash FROM users WHERE id = %i', $user->id);
        $this->assertIsString($storedHash);
        $this->assertFalse(password_needs_rehash($storedHash, PASSWORD_DEFAULT));
        $this->assertTrue(password_verify($password, $storedHash));
        $this->assertSame($storedHash, $user->passwordHash);
    }

    public function testAttemptLoginDoesNotSaveUserWhenHashIsCurrent(): void
    {
        $password = 'correctpassword';
        $hash = password_hash($password, PASSWORD_DEFAULT);

        $userMock = $this->createMock(User::class);
        $userMock->id = 42;
        $userMock->passwordHash = $hash;
        $userMock->email = 'test@example.com';
        $userMock->expects($this->never())->method('save');

        $this->entityFactoryMock->method('findOneBy')->willReturn($userMock);

        $result = $this->authService->attemptLogin('test@example.com', $password, '127.0.0.1');

        $this->assertTrue($result['success']);
        $this->assertSame($hash, $userMock->passwordHash);
    }

    public function testAttemptLoginDoesNotUpgradeHashOnWrongPassword(): void
    {
        $hash = password_hash('correctpassword', PASSWORD_BCRYPT, ['cost' => 10]);

        $userMock = $this->createMock(User::class);
        $userMock->id = 42;
        $userMock->passwordHash = $hash;
        $userMock->email = 'test@example.com';
        $userMock->expects($this->never())->method('save');

        $this->entityFactoryMock->method('findOneBy')->willReturn($userMock);

        $result = $this->authService->attemptLogin('test@example.com', 'wrongpassword', '127.0.0.1');

        $this->assertFalse($result['success']);
        $this->assertSame($hash, $userMock->passwordHash);
    }

    public function testAttemptLoginStillSucceedsWhenHashUpgradeCannotBeSaved(): void
    {
        $password = 'correctpassword';

        $userMock = $this->createMock(User::class);
        $userMock->id = 42;
        $oldHash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 10]);
        $userMock->passwordHash = $oldHash;
        $userMock->email = 'test@example.com';
        $userMock->expects($this->once())
            ->method('save')
            ->willThrowException(new \RuntimeException('database unavailable'));

        $this->entityFactoryMock->method('findOneBy')->willReturn($userMock);

        $this->loggerMock->expects($this->once())
            ->method('warning')
            ->with('Password hash upgrade failed', $this->anything());

        $result = $this->authService->attemptLogin('test@example.com', $password, '127.0.0.1');

        $this->assertTrue($result['success']);
        $this->assertTrue($this->authService->isLoggedIn());
        // The entity must not keep a hash that the database does not hold
        $this->assertSame($oldHash, $userMock->passwordHash);
    }

    /**
     * A failed login must cost the same whether or not the account exists.
     *
     * Compares medians, so one slow run on a busy machine does not decide the result. The unfixed
     * difference was about 4x, well outside the bound.
     */
    #[Group('slow')]
    public function testWrongPasswordTakesSimilarTimeForKnownAndUnknownUsers(): void
    {
        $userMock = $this->createMock(User::class);
        $userMock->id = 42;
        $userMock->passwordHash = password_hash('correctpassword', PASSWORD_DEFAULT);
        $userMock->email = 'known@example.com';

        $this->entityFactoryMock->method('findOneBy')->willReturnCallback(
            static fn(string $class, array $criteria): ?User =>
                $criteria['email'] === 'known@example.com' ? $userMock : null
        );

        $known = [];
        $unknown = [];
        // Interleaved so load on the machine affects both sides alike.
        for ($i = 0; $i < 5; $i++) {
            $known[] = $this->timeFailedLogin('known@example.com');
            $unknown[] = $this->timeFailedLogin('unknown@example.com');
        }

        $ratio = $this->median($known) / $this->median($unknown);

        $this->assertGreaterThan(1 / 1.5, $ratio, 'Unknown-user login is slower than known-user login');
        $this->assertLessThan(1.5, $ratio, 'Unknown-user login is faster than known-user login');
    }

    /**
     * Runs a failing login and returns the hash the password was verified against.
     */
    private function captureVerifiedHash(): string
    {
        $authService = new class (
            $this->entityFactoryMock,
            $this->loginAttemptManagerMock,
            $this->rememberTokenManagerMock,
            $this->loggerMock
        ) extends AuthService {
            /** @var list<string> */
            public array $verifiedHashes = [];

            public function verifyPassword(#[\SensitiveParameter] string $password, #[\SensitiveParameter] string $hash): bool
            {
                $this->verifiedHashes[] = $hash;

                return parent::verifyPassword($password, $hash);
            }
        };

        $result = $authService->attemptLogin('nobody@example.com', 'password', '127.0.0.1');

        $this->assertFalse($result['success']);
        $this->assertCount(1, $authService->verifiedHashes);

        return $authService->verifiedHashes[0];
    }

    /**
     * Fails when PHP's default cost moves away from the hard-coded dummy hash, which would make
     * unknown-user logins measurably faster than real ones again.
     */
    private function assertDummyHashMatchesPasswordDefault(string $hash): void
    {
        $this->assertSame(60, strlen($hash));
        $this->assertSame('bcrypt', password_get_info($hash)['algoName']);
        $this->assertFalse(
            password_needs_rehash($hash, PASSWORD_DEFAULT),
            'The dummy hash no longer matches PASSWORD_DEFAULT; regenerate it at the new default cost.'
        );
    }

    private function timeFailedLogin(string $email): float
    {
        $start = hrtime(true);
        $result = $this->authService->attemptLogin($email, 'wrongpassword', '127.0.0.1');
        $elapsed = (float) (hrtime(true) - $start);

        $this->assertFalse($result['success']);

        return $elapsed;
    }

    /**
     * @param non-empty-list<float> $values
     */
    private function median(array $values): float
    {
        sort($values);

        return $values[intdiv(count($values), 2)];
    }
}
