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

    /**
     * Emails the lookup resolves to another stored address, as a case- and accent-insensitive
     * collation on the users table would. SQLite compares bytes and cannot produce such a match.
     *
     * @var array<string, string>
     */
    private array $collationEqual = [];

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
        $this->collationEqual = [];

        $lookups = &$this->lookups;
        $collationEqual = &$this->collationEqual;
        $entityFactory = new class ($this->db, $lookups, $collationEqual) extends EntityFactory {
            /**
             * @param list<array<string, mixed>> $lookups
             * @param array<string, string> $collationEqual
             */
            public function __construct(MeekroDB $db, private array &$lookups, private array &$collationEqual)
            {
                parent::__construct($db);
            }

            public function findOneBy(string $entityClass, array $criteria): ?EntityInterface
            {
                $this->lookups[] = $criteria;
                if (isset($criteria['email'], $this->collationEqual[$criteria['email']])) {
                    $criteria['email'] = $this->collationEqual[$criteria['email']];
                }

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

            public function verifyPassword(#[\SensitiveParameter] string $password, #[\SensitiveParameter] string $hash): bool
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
        $this->assertSame(
            AuthService::UNKNOWN_IP_ADDRESS,
            $this->db->queryFirstField('SELECT ip_address FROM remember_tokens')
        );

        $this->db->query('UPDATE remember_tokens SET ip_address = %s', '203.0.113.10');
        $_COOKIE[RememberTokenManager::COOKIE_NAME] = $this->authService->cookies[0]['value'];
        try {
            $this->assertTrue($this->authService->attemptRememberMeLogin('Mozilla/5.0', $ip));
        } finally {
            unset($_COOKIE[RememberTokenManager::COOKIE_NAME]);
        }
        $this->assertSame(
            AuthService::UNKNOWN_IP_ADDRESS,
            $this->db->queryFirstField('SELECT ip_address FROM remember_tokens')
        );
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
        $this->assertSame([], $this->placeholderWarnings());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function networkKeys(): iterable
    {
        yield 'IPv6 network' => ['2001:db8:1:2::/64'];
        yield 'IPv4 network' => ['203.0.113.0/24'];
        yield 'whole IPv6 space' => ['::/0'];
        yield 'single IPv4 host' => ['203.0.113.10/32'];
        yield 'single IPv6 host, longest form' => ['2001:0db8:0001:0002:0003:0004:0005:0006/128'];
    }

    #[DataProvider('networkKeys')]
    public function testANetworkKeyIsStoredAsGiven(string $key): void
    {
        $this->assertSame(self::FAILURE, $this->authService->attemptLogin(self::EMAIL, 'wrong-password', $key));
        $this->assertSame($key, $this->db->queryFirstField('SELECT ip_address FROM login_attempts'));

        $user = $this->authService->findUserByEmail(self::EMAIL);
        $this->assertNotNull($user);
        $this->authService->login($user, true, 'Mozilla/5.0', $key);
        $this->assertSame($key, $this->db->queryFirstField('SELECT ip_address FROM remember_tokens'));

        $this->db->query('UPDATE remember_tokens SET ip_address = %s', '203.0.113.99');
        $_COOKIE[RememberTokenManager::COOKIE_NAME] = $this->authService->cookies[0]['value'];
        try {
            $this->assertTrue($this->authService->attemptRememberMeLogin('Mozilla/5.0', $key));
        } finally {
            unset($_COOKIE[RememberTokenManager::COOKIE_NAME]);
        }
        $this->assertSame($key, $this->db->queryFirstField('SELECT ip_address FROM remember_tokens'));
        $this->assertSame([], $this->placeholderWarnings());
    }

    public function testClientsAreLockedOutByTheirOwnNetworkKey(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->authService->attemptLogin("nobody-{$i}@example.com", 'wrong-password', '2001:db8:1:2::/64');
        }

        $this->assertGreaterThan(0, $this->authService->getLockoutSeconds('other@example.com', '2001:db8:1:2::/64'));
        $this->assertSame(0, $this->authService->getLockoutSeconds('other@example.com', '2001:db8:1:3::/64'));
        $this->assertSame(0, $this->authService->getLockoutSeconds('other@example.com', 'not an address'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function malformedNetworkKeys(): iterable
    {
        yield 'IPv6 prefix too long' => ['2001:db8::/129'];
        yield 'IPv4 prefix too long' => ['1.2.3.4/33'];
        yield 'prefix with a leading zero' => ['1.2.3.4/08'];
        yield 'not an address before the prefix' => ['garbage/64'];
        yield 'no prefix' => ['1.2.3.4/'];
        yield 'signed prefix' => ['1.2.3.4/+8'];
        yield 'prefix followed by a line break' => ["1.2.3.4/8\n"];
        yield 'two prefixes' => ['1.2.3.4/8/8'];
        yield 'over the column length' => ['0000:0000:0000:0000:0000:ffff:203.100.113.210/128'];
    }

    #[DataProvider('malformedNetworkKeys')]
    public function testAMalformedNetworkKeyIsRecordedUnderThePlaceholder(string $key): void
    {
        $this->authService->attemptLogin(self::EMAIL, 'wrong-password', $key);

        $this->assertSame(
            AuthService::UNKNOWN_IP_ADDRESS,
            $this->db->queryFirstField('SELECT ip_address FROM login_attempts')
        );
    }

    #[DataProvider('unstorableIpAddresses')]
    public function testReplacingAClientAddressIsLoggedWithoutTheAddress(string $ip): void
    {
        $this->authService->attemptLogin('nobody@example.com', 'wrong-password', $ip);

        $warnings = $this->placeholderWarnings();
        $this->assertCount(1, $warnings);
        $this->assertSame(['length' => strlen($ip), 'recorded_as' => AuthService::UNKNOWN_IP_ADDRESS], $warnings[0]);
        foreach ($this->logger->records as $record) {
            if ($ip !== '') {
                $this->assertNotContains($ip, $record['context']);
            }
        }
    }

    public function testTheLockoutOfAClientWithoutAnIpAddressIsReadUnderThePlaceholder(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->authService->attemptLogin("nobody-{$i}@example.com", 'wrong-password', 'unknown');
        }
        $this->logger->records = [];

        $this->assertGreaterThan(0, $this->authService->getLockoutSeconds('other@example.com', 'not an address'));
        $this->assertCount(1, $this->placeholderWarnings());
        $this->assertSame(0, $this->authService->getLockoutSeconds('other@example.com', self::IP));
    }

    public function testAVariantTheLookupResolvesToAnAccountIsCountedUnderTheAccountsAddress(): void
    {
        $variant = 'sómeone@example.com';
        $this->collationEqual[$variant] = self::EMAIL;

        for ($i = 1; $i <= 10; $i++) {
            $result = $this->authService->attemptLogin($variant, 'wrong-password', "198.51.100.{$i}");
            $this->assertSame(self::FAILURE, $result);
        }

        $this->assertSame([self::EMAIL], $this->db->queryFirstColumn('SELECT DISTINCT email FROM login_attempts'));
        $this->assertGreaterThan(0, $this->authService->getLockoutSeconds(self::EMAIL, self::IP));
        $this->assertGreaterThan(0, $this->authService->getLockoutSeconds($variant, self::IP));

        $blocked = $this->authService->attemptLogin(self::EMAIL, self::PASSWORD, self::IP);
        $this->assertFalse($blocked['success']);
        $this->assertGreaterThan(0, $blocked['lockoutSeconds'] ?? 0);
    }

    public function testFailuresOnTheAccountsAddressLockOutAVariantOfIt(): void
    {
        $variant = 'sómeone@example.com';
        $this->collationEqual[$variant] = self::EMAIL;

        for ($i = 1; $i <= 10; $i++) {
            $this->authService->attemptLogin(self::EMAIL, 'wrong-password', "198.51.100.{$i}");
        }

        $blocked = $this->authService->attemptLogin($variant, self::PASSWORD, self::IP);

        $this->assertFalse($blocked['success']);
        $this->assertGreaterThan(0, $blocked['lockoutSeconds'] ?? 0);
        $this->assertFalse($this->authService->isLoggedIn());
    }

    public function testASuccessfulLoginThroughAVariantClearsTheAccountsFailuresFromThatAddress(): void
    {
        $variant = 'sómeone@example.com';
        $this->collationEqual[$variant] = self::EMAIL;
        $this->authService->attemptLogin(self::EMAIL, 'wrong-password', self::IP);

        $this->assertTrue($this->authService->attemptLogin($variant, self::PASSWORD, self::IP)['success']);

        $this->assertSame(
            [['email' => self::EMAIL, 'successful' => 1]],
            array_map(
                static fn (array $row): array => ['email' => $row['email'], 'successful' => (int) $row['successful']],
                $this->db->query('SELECT email, successful FROM login_attempts')
            )
        );
    }

    public function testAnUnknownEmailIsStillCountedUnderItself(): void
    {
        for ($i = 1; $i <= 10; $i++) {
            $this->authService->attemptLogin('nobody@example.com', 'wrong-password', "198.51.100.{$i}");
        }

        $this->assertSame(
            ['nobody@example.com'],
            $this->db->queryFirstColumn('SELECT DISTINCT email FROM login_attempts')
        );
        $this->assertGreaterThan(0, $this->authService->getLockoutSeconds('nobody@example.com', self::IP));
        $this->assertSame(0, $this->authService->getLockoutSeconds('nobody-else@example.com', self::IP));
    }

    public function testALockedOutLoginDoesNotVerifyAPasswordWhetherOrNotTheAccountExists(): void
    {
        foreach ([self::EMAIL, 'nobody@example.com'] as $email) {
            for ($i = 1; $i <= 10; $i++) {
                TestDataFactory::createLoginAttempt($this->db, ['email' => $email, 'ip_address' => "198.51.100.{$i}"]);
            }
        }
        $entityFactory = new EntityFactory($this->db);
        $authService = new class (
            $entityFactory,
            new LoginAttemptManager($this->db, $entityFactory),
            new RememberTokenManager($this->db, $entityFactory),
            $this->logger
        ) extends AuthService {
            public int $verifications = 0;

            public function verifyPassword(
                #[\SensitiveParameter] string $password,
                #[\SensitiveParameter] string $hash
            ): bool {
                $this->verifications++;

                return parent::verifyPassword($password, $hash);
            }
        };

        $known = $authService->attemptLogin(self::EMAIL, self::PASSWORD, self::IP);
        $unknown = $authService->attemptLogin('nobody@example.com', self::PASSWORD, self::IP);

        $this->assertSame(array_keys($known), array_keys($unknown));
        $this->assertSame(['success', 'error', 'lockoutSeconds'], array_keys($known));
        $this->assertSame($known['error'], $unknown['error']);
        $this->assertSame(0, $authService->verifications);
    }

    /**
     * @return list<array<array-key, mixed>> The context of each warning about a replaced client address.
     */
    private function placeholderWarnings(): array
    {
        $contexts = [];
        foreach ($this->logger->records as $record) {
            if ($record['level'] === 'warning' && str_starts_with($record['message'], 'Client address')) {
                $contexts[] = $record['context'];
            }
        }

        return $contexts;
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
