<?php

declare(strict_types=1);

namespace Tests\CrisperCode\Service;

use CrisperCode\Entity\EntityInterface;
use CrisperCode\EntityFactory;
use CrisperCode\EntityManager\LoginAttemptManager;
use CrisperCode\EntityManager\RememberTokenManager;
use CrisperCode\Service\AuthService;
use MeekroDB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TestDataFactory;
use Tests\CrisperCode\Fixtures\CookieRecordingAuthService;
use Tests\CrisperCode\Fixtures\RecordingLogger;

/**
 * A login whose email or IP address the attempts table cannot store. SQLite enforces neither length
 * nor encoding, so these assert on what is looked up and what is stored, not on an error.
 */
class AuthServiceLoginInputTest extends TestCase
{
    private const EMAIL = 'someone@example.com';
    private const PASSWORD = 'correct-password';
    private const IP = '203.0.113.10';
    private const FAILURE = ['success' => false, 'error' => 'Invalid email or password.'];

    private MeekroDB $db;
    private RecordingLogger $logger;
    private CookieRecordingAuthService $authService;

    /** @var list<array<string, mixed>> Criteria of every user lookup. */
    private array $lookups = [];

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
        $this->logger = new RecordingLogger();
        $this->lookups = [];

        $lookups = &$this->lookups;
        $entityFactory = new class ($this->db, $lookups) extends EntityFactory {
            /**
             * @param list<array<string, mixed>> $lookups
             */
            public function __construct(MeekroDB $db, private array &$lookups)
            {
                parent::__construct($db);
            }

            public function findOneBy(string $entityClass, array $criteria): ?EntityInterface
            {
                $this->lookups[] = $criteria;

                return parent::findOneBy($entityClass, $criteria);
            }
        };

        $this->authService = new CookieRecordingAuthService(
            $entityFactory,
            new LoginAttemptManager($this->db, $entityFactory),
            new RememberTokenManager($this->db, $entityFactory),
            $this->logger
        );

        TestDataFactory::createUser($this->db, [
            'email' => self::EMAIL,
            'password_hash' => password_hash(self::PASSWORD, PASSWORD_DEFAULT),
        ]);
    }

    protected function tearDown(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unstorableEmails(): iterable
    {
        yield 'longer than an address can be' => [str_repeat('a', 250) . '@example.com'];
        yield 'one character over the limit' => [str_repeat('a', 243) . '@example.com'];
        yield 'not valid UTF-8' => ["some\xFFone@example.com"];
        yield 'truncated UTF-8 sequence' => ["someone@example.com\xE2\x80"];
        yield 'NUL inside' => ["some\x00one@example.com"];
        yield 'line break inside' => ["someone@example.com\r\nx"];
        yield 'C1 control character' => ["some\u{0085}one@example.com"];
        yield 'the account padded with zero-width characters' => [self::paddedAccountEmail()];
    }

    #[DataProvider('unstorableEmails')]
    public function testAnUnstorableEmailIsRefusedLikeAWrongPassword(string $email): void
    {
        $result = $this->authService->attemptLogin($email, self::PASSWORD, self::IP, true, 'Mozilla/5.0');

        $this->assertSame(self::FAILURE, $result);
        $this->assertFalse($this->authService->isLoggedIn());
        $this->assertSame([], $this->authService->cookies);
        $this->assertSame([], $this->lookups, 'No user may be looked up for such an address.');
    }

    #[DataProvider('unstorableEmails')]
    public function testTheAttemptIsRecordedInAFormTheColumnAccepts(string $email): void
    {
        $this->authService->attemptLogin($email, self::PASSWORD, self::IP);

        $rows = $this->db->query('SELECT * FROM login_attempts');
        $this->assertCount(1, $rows);
        $this->assertSame(self::IP, $rows[0]['ip_address']);
        $this->assertSame(0, (int) $rows[0]['successful']);
        $this->assertTrue(mb_check_encoding($rows[0]['email'], 'UTF-8'));
        $this->assertLessThanOrEqual(255, mb_strlen($rows[0]['email'], 'UTF-8'));
        $this->assertDoesNotMatchRegularExpression('/\p{Cc}/u', $rows[0]['email']);
        $this->assertStringNotContainsString('@', $rows[0]['email'], 'The stand-in must not look like an address.');
    }

    #[DataProvider('unstorableEmails')]
    public function testTheSubmittedAddressIsNotLogged(string $email): void
    {
        $this->authService->attemptLogin($email, self::PASSWORD, self::IP);

        $this->assertNotSame([], $this->logger->records);
        foreach ($this->logger->records as $record) {
            $this->assertNotContains(strtolower(trim($email)), $record['context']);
            $this->assertNotContains($email, $record['context']);
        }
    }

    public function testAnUnstorableEmailCostsOnePasswordVerificationLikeAnyOtherFailure(): void
    {
        $entityFactory = new EntityFactory($this->db);
        $authService = new class (
            $entityFactory,
            new LoginAttemptManager($this->db, $entityFactory),
            new RememberTokenManager($this->db, $entityFactory),
            $this->logger
        ) extends AuthService {
            /** @var list<string> */
            public array $verifiedAgainst = [];

            public function verifyPassword(string $password, string $hash): bool
            {
                $this->verifiedAgainst[] = $hash;

                return parent::verifyPassword($password, $hash);
            }
        };

        $authService->attemptLogin('nobody@example.com', self::PASSWORD, self::IP);
        $authService->attemptLogin(self::paddedAccountEmail(), self::PASSWORD, self::IP);

        $this->assertCount(2, $authService->verifiedAgainst);
        $this->assertSame($authService->verifiedAgainst[0], $authService->verifiedAgainst[1]);
    }

    public function testAPaddedVariantOfAnAccountsAddressDoesNotCountAgainstTheAccount(): void
    {
        for ($i = 1; $i <= 10; $i++) {
            $this->authService->attemptLogin(self::paddedAccountEmail(), 'wrong-password', "198.51.100.{$i}");
        }

        $this->assertSame(
            0,
            (int) $this->db->queryFirstField('SELECT COUNT(*) FROM login_attempts WHERE email = %s', self::EMAIL)
        );
        $this->assertSame(0, $this->authService->getLockoutSeconds(self::EMAIL, self::IP));
        $this->assertTrue($this->authService->attemptLogin(self::EMAIL, self::PASSWORD, self::IP)['success']);
    }

    public function testUnstorableEmailsStillLockOutTheAddressTheyComeFrom(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $result = $this->authService->attemptLogin("attempt-{$i}\x00@example.com", 'wrong-password', self::IP);
            $this->assertSame(self::FAILURE, $result);
        }

        $blocked = $this->authService->attemptLogin(self::EMAIL, self::PASSWORD, self::IP);

        $this->assertFalse($blocked['success']);
        $this->assertGreaterThan(0, $blocked['lockoutSeconds'] ?? 0);
    }

    public function testDifferentUnstorableEmailsDoNotLockEachOtherOut(): void
    {
        for ($i = 1; $i <= 10; $i++) {
            $this->authService->attemptLogin("first\x00@example.com", 'wrong-password', "198.51.100.{$i}");
        }

        $this->assertGreaterThan(0, $this->authService->getLockoutSeconds("first\x00@example.com", self::IP));
        $this->assertSame(0, $this->authService->getLockoutSeconds("second\x00@example.com", self::IP));
        $this->assertSame(
            self::FAILURE,
            $this->authService->attemptLogin("second\x00@example.com", 'wrong-password', self::IP)
        );
    }

    public function testTheLongestAddressThatCanExistIsStillLookedUp(): void
    {
        $email = str_repeat('a', 242) . '@example.com';
        $this->assertSame(254, strlen($email));

        $this->assertSame(self::FAILURE, $this->authService->attemptLogin($email, self::PASSWORD, self::IP));

        $this->assertSame([['email' => $email]], $this->lookups);
        $this->assertSame($email, $this->db->queryFirstField('SELECT email FROM login_attempts'));
    }

    public function testAnAddressIsMeasuredInCharactersNotBytes(): void
    {
        $email = str_repeat('é', 200) . '@example.com';

        $this->authService->attemptLogin($email, self::PASSWORD, self::IP);

        $this->assertSame([['email' => $email]], $this->lookups);
    }

    #[DataProvider('unstorableEmails')]
    public function testFindUserByEmailFindsNobodyForAnUnstorableEmailWithoutAsking(string $email): void
    {
        $this->assertNull($this->authService->findUserByEmail($email));
        $this->assertSame([], $this->lookups);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unstorableIpAddresses(): iterable
    {
        yield 'longer than the column' => [str_repeat('1', 46)];
        yield 'not an address' => ['unknown'];
        yield 'not valid UTF-8' => ["203.0.113.\xFF"];
        yield 'empty' => [''];
        yield 'address with a port' => ['203.0.113.10:443'];
    }

    #[DataProvider('unstorableIpAddresses')]
    public function testAFailedLoginFromSomethingThatIsNotAnIpAddressIsRecordedUnderAPlaceholder(string $ip): void
    {
        $result = $this->authService->attemptLogin(self::EMAIL, 'wrong-password', $ip);

        $this->assertSame(self::FAILURE, $result);
        $stored = $this->db->queryFirstField('SELECT ip_address FROM login_attempts');
        $this->assertNotFalse(filter_var($stored, FILTER_VALIDATE_IP));
        $this->assertGreaterThan(0, $this->failuresUntilLockedOut(self::EMAIL, $ip));
    }

    #[DataProvider('unstorableIpAddresses')]
    public function testARememberedLoginFromSomethingThatIsNotAnIpAddressStoresAPlaceholder(string $ip): void
    {
        $result = $this->authService->attemptLogin(self::EMAIL, self::PASSWORD, $ip, true, 'Mozilla/5.0');

        $this->assertTrue($result['success']);
        foreach (['login_attempts', 'remember_tokens'] as $table) {
            $stored = $this->db->queryFirstField('SELECT ip_address FROM %b', $table);
            $this->assertNotFalse(filter_var($stored, FILTER_VALIDATE_IP), $table);
        }
    }

    #[DataProvider('unstorableIpAddresses')]
    public function testLoginAndRememberMeLoginStoreAPlaceholderForSomethingThatIsNotAnIpAddress(string $ip): void
    {
        $user = $this->authService->findUserByEmail(self::EMAIL);
        $this->assertNotNull($user);

        $this->authService->login($user, true, 'Mozilla/5.0', $ip);
        $this->assertSame('0.0.0.0', $this->db->queryFirstField('SELECT ip_address FROM remember_tokens'));

        $this->db->query('UPDATE remember_tokens SET ip_address = %s', '203.0.113.10');
        $_COOKIE[RememberTokenManager::COOKIE_NAME] = $this->authService->cookies[0]['value'];
        try {
            $this->assertTrue($this->authService->attemptRememberMeLogin('Mozilla/5.0', $ip));
        } finally {
            unset($_COOKIE[RememberTokenManager::COOKIE_NAME]);
        }
        $this->assertSame('0.0.0.0', $this->db->queryFirstField('SELECT ip_address FROM remember_tokens'));
    }

    public function testValidIpAddressesAreStoredAsGiven(): void
    {
        foreach (['203.0.113.10', '2001:db8::1', '::ffff:203.0.113.10'] as $ip) {
            $this->authService->attemptLogin('nobody@example.com', 'wrong-password', $ip);
        }

        $this->assertSame(
            ['203.0.113.10', '2001:db8::1', '::ffff:203.0.113.10'],
            $this->db->queryFirstColumn('SELECT ip_address FROM login_attempts ORDER BY id')
        );
    }

    /**
     * Fails logins until one is blocked, so the lockout is shown to apply to the value as submitted.
     */
    private function failuresUntilLockedOut(string $email, string $ip): int
    {
        for ($i = 1; $i <= 6; $i++) {
            $result = $this->authService->attemptLogin($email, 'wrong-password', $ip);
            if (isset($result['lockoutSeconds'])) {
                return $i;
            }
        }

        return 0;
    }

    /**
     * Zero-width characters are ignored by MariaDB's utf8mb4_unicode_ci, so there this compares equal
     * to the account's own address.
     */
    private static function paddedAccountEmail(): string
    {
        return self::EMAIL . str_repeat("\u{200B}", 300);
    }
}
