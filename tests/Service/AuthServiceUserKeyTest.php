<?php

declare(strict_types=1);

namespace Tests\CrisperCode\Service;

use CrisperCode\Database\SchemaManager;
use CrisperCode\Entity\User;
use CrisperCode\Entity\UserKey;
use CrisperCode\EntityFactory;
use CrisperCode\EntityManager\LoginAttemptManager;
use CrisperCode\EntityManager\RememberTokenManager;
use CrisperCode\Sentry\TracedAuthService;
use CrisperCode\Service\UserKeyService;
use CrisperCode\Service\UserKeyUnavailable;
use DI\ContainerBuilder;
use MeekroDB;
use MeekroDBException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use TestDataFactory;
use Tests\CrisperCode\Fixtures\CookieRecordingAuthService;
use Tests\CrisperCode\Fixtures\HashCalls;
use Tests\CrisperCode\Fixtures\RecordingLogger;

class AuthServiceUserKeyTest extends TestCase
{
    private const EMAIL = 'someone@example.com';
    private const COMPOSED = "caf\u{e9}-password";
    private const DECOMPOSED = "cafe\u{301}-password";
    private const IP = '203.0.113.10';

    private static string $bcryptHash;

    private MeekroDB $db;
    private EntityFactory $entityFactory;
    private RememberTokenManager $tokens;
    private UserKeyService $userKeys;
    private RecordingLogger $logger;
    private User $user;
    private string $key;

    /** @var list<string> */
    private array $queries = [];

    public static function setUpBeforeClass(): void
    {
        self::$bcryptHash = password_hash(self::COMPOSED, PASSWORD_DEFAULT);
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
        (new SchemaManager($this->db))->setQuiet(true)->syncTable(UserKey::class);
        $this->entityFactory = new EntityFactory($this->db);
        $this->tokens = new RememberTokenManager($this->db, $this->entityFactory);
        $this->userKeys = new UserKeyService($this->entityFactory);
        $this->logger = new RecordingLogger();

        $this->user = TestDataFactory::createUser($this->db, [
            'email' => self::EMAIL,
            'password_hash' => 'uk1$' . self::$bcryptHash,
        ]);
        $this->key = $this->userKeys->create($this->user->id, self::COMPOSED);

        $this->db->addHook('pre_run', function (array $args): void {
            $this->queries[] = $args['query'];
        });
        HashCalls::$verifiedAgainst = [];
    }

    protected function tearDown(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
        session_id('');
        $_SESSION = [];
        unset($_COOKIE[RememberTokenManager::COOKIE_NAME]);
    }

    public function testWithoutTheServiceNothingTouchesTheTable(): void
    {
        $this->user->passwordHash = self::$bcryptHash;
        $this->user->save();
        $authService = $this->authService(withUserKeys: false);

        $this->assertTrue($authService->attemptLogin(self::EMAIL, self::COMPOSED, self::IP, true)['success']);
        $this->assertSame(
            hash_pbkdf2('sha256', self::COMPOSED, (string) $this->user->id, 100000, 32, true),
            $authService->getEncryptionKey()
        );
        $this->holdCookie($authService->cookies[0]['value']);
        $_SESSION = [];
        $authService->resetState();
        $this->assertTrue($authService->attemptRememberMeLogin('Mozilla/5.0', self::IP));
        $authService->resetState();
        $this->assertTrue($authService->isLoggedIn());
        $authService->login($this->user, true);
        $authService->logout();

        $this->assertNotSame([], $this->queries);
        $this->assertSame([], $this->userKeyQueries());
    }

    public function testWithoutTheServicePasswordsAreHashedAndVerifiedAsGiven(): void
    {
        $authService = $this->authService(withUserKeys: false);

        $this->assertStringStartsWith('$2y$', $authService->hashPassword(self::COMPOSED));
        $this->assertTrue($authService->verifyPassword(self::COMPOSED, self::$bcryptHash));
        $this->assertFalse($authService->verifyPassword(self::DECOMPOSED, self::$bcryptHash));
        $this->assertFalse($authService->verifyPassword(self::COMPOSED, 'uk1$' . self::$bcryptHash));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function spellings(): array
    {
        return ['composed' => [self::COMPOSED], 'decomposed' => [self::DECOMPOSED]];
    }

    #[DataProvider('spellings')]
    public function testALoginGivesTheStoredKey(string $password): void
    {
        $authService = $this->authService();

        $this->assertTrue($authService->attemptLogin(self::EMAIL, $password, self::IP)['success']);

        $this->assertSame($this->key, $authService->getEncryptionKey());
        $authService->resetState();
        $this->assertSame($this->user->id, $authService->getUser()?->id);
    }

    #[DataProvider('spellings')]
    public function testAHashHasThePrefixAndFitsEitherSpelling(string $password): void
    {
        $authService = $this->authService();

        $hash = $authService->hashPassword($password);

        $this->assertStringStartsWith('uk1$$2y$', $hash);
        $this->assertTrue($authService->verifyPassword(self::COMPOSED, $hash));
        $this->assertTrue($authService->verifyPassword(self::DECOMPOSED, $hash));
        $this->assertFalse($authService->verifyPassword('another-password', $hash));
    }

    /**
     * @return array<string, array{string, bool, string}>
     */
    public static function refusedPasswords(): array
    {
        return [
            'unknown email' => ['nobody@example.com', true, self::COMPOSED],
            'hash without the prefix' => [self::EMAIL, false, self::COMPOSED],
            'wrong password' => [self::EMAIL, true, 'wrong-password'],
        ];
    }

    #[DataProvider('refusedPasswords')]
    public function testEveryRefusedPasswordCostsOneBcryptRun(string $email, bool $prefixed, string $password): void
    {
        $this->user->passwordHash = ($prefixed ? 'uk1$' : '') . self::$bcryptHash;
        $this->user->save();

        $result = $this->authService()->attemptLogin($email, $password, self::IP);

        $this->assertSame(['success' => false, 'error' => 'Invalid email or password.'], $result);
        $this->assertCount(1, HashCalls::$verifiedAgainst);
        $hash = HashCalls::$verifiedAgainst[0];
        $this->assertSame('bcrypt', password_get_info($hash)['algoName']);
        $this->assertFalse(password_needs_rehash($hash, PASSWORD_DEFAULT));
        $this->assertSame($password === 'wrong-password', $hash === self::$bcryptHash);
        $this->assertSame([], $this->userKeyQueries());
        $this->assertSame(1, $this->rowCount('login_attempts'));
    }

    public function testACurrentHashIsNotReplacedAtLogin(): void
    {
        $this->authService()->attemptLogin(self::EMAIL, self::COMPOSED, self::IP);

        $this->assertSame('uk1$' . self::$bcryptHash, $this->storedHash());
    }

    public function testAnUpgradedHashKeepsThePrefix(): void
    {
        $this->user->passwordHash = 'uk1$' . password_hash(self::COMPOSED, PASSWORD_BCRYPT, ['cost' => 4]);
        $this->user->save();

        $this->assertTrue($this->authService()->attemptLogin(self::EMAIL, self::COMPOSED, self::IP)['success']);

        $this->assertStringStartsWith('uk1$$2y$', $this->storedHash());
        $this->assertFalse(password_needs_rehash(substr($this->storedHash(), 4), PASSWORD_DEFAULT));
        $this->assertTrue($this->authService()->verifyPassword(self::COMPOSED, $this->storedHash()));
    }

    public function testALoginWhoseKeyDoesNotUnlockIsRefused(): void
    {
        $other = TestDataFactory::createUser($this->db, [
            'email' => 'other@example.com',
            'password_hash' => 'uk1$' . self::$bcryptHash,
        ]);
        $authService = $this->authService();
        $this->startLogin($other, $this->userKeys->create($other->id, self::COMPOSED));
        $cookie = $this->rememberCookie($other, null);
        $attempts = new LoginAttemptManager($this->db, $this->entityFactory);
        $attempts->recordAttempt(self::EMAIL, self::IP, false);
        $session = $_SESSION;
        $this->deleteKey();

        $result = $authService->attemptLogin(self::EMAIL, self::COMPOSED, self::IP, true);

        $this->assertSame([
            'success' => false,
            'error' => 'Your encryption key could not be unlocked.',
            'keyUnavailable' => true,
        ], $result);
        $this->assertSame(['Login refused: encryption key unavailable'], $this->logger->messages('critical'));
        $this->assertStringNotContainsString(self::COMPOSED, print_r($this->logger->records, true));
        $this->assertSame(1, $this->rowCount('login_attempts'), 'The refusal was recorded, or cleared the failures.');

        $this->assertSame($session, $_SESSION);
        $this->assertSame([], $authService->cookies);
        $this->assertSame(1, $this->rowCount('remember_tokens'));
        $this->assertSame($cookie, $_COOKIE[RememberTokenManager::COOKIE_NAME]);
        $authService->resetState();
        $this->assertSame($other->id, $authService->getUser()?->id);
    }

    public function testAnUnverifiedUserIsRefusedBeforeTheKeyIsRead(): void
    {
        $result = $this->authService(requireVerifiedEmail: true)
            ->attemptLogin(self::EMAIL, self::COMPOSED, self::IP);

        $this->assertTrue($result['emailNotVerified'] ?? false);
        $this->assertSame([], $this->userKeyQueries());
    }

    public function testADatabaseErrorAtLoginIsNotTakenForAnUnavailableKey(): void
    {
        $this->db->query('DROP TABLE user_keys');
        $authService = $this->authService();

        try {
            $authService->attemptLogin(self::EMAIL, self::COMPOSED, self::IP);
            $this->fail('The error was hidden.');
        } catch (MeekroDBException) {
        }

        $this->assertNull($authService->getEncryptionKey());
        $this->assertSame(0, $this->rowCount('login_attempts'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function reasonsAKeyIsNotCurrent(): array
    {
        return [
            'another key' => ['another key'],
            'no key' => ['no key'],
            'deleted row' => ['deleted row'],
            'hash without the prefix' => ['hash without the prefix'],
        ];
    }

    #[DataProvider('reasonsAKeyIsNotCurrent')]
    public function testASessionWhoseKeyIsNotCurrentIsEnded(string $reason): void
    {
        $this->startLogin($this->user, $this->keyFor($reason));
        $_SESSION['app_data'] = 'secret';
        $sessionId = session_id();
        $authService = $this->authService();
        $this->rememberCookie($this->user, $this->key);

        $this->assertNull($authService->getUser());

        $this->assertArrayNotHasKey('auth_user_id', $_SESSION);
        $this->assertArrayNotHasKey('app_data', $_SESSION);
        $this->assertNull($authService->getEncryptionKey());
        $this->assertNotSame($sessionId, session_id());
        $this->assertSame(['Session ended: encryption key not current'], $this->logger->messages('info'));
        $this->assertFalse($authService->attemptRememberMeLogin('Mozilla/5.0', self::IP), 'The cookie is spent.');
        $this->assertSame([], $authService->cookies);
        $this->assertSame(1, $this->rowCount('remember_tokens'));
    }

    public function testTheNextRequestMayUseTheCookieOfAnEndedSession(): void
    {
        $this->startLogin($this->user, str_repeat('k', 32));
        $authService = $this->authService();
        $this->rememberCookie($this->user, $this->key);
        $this->assertNull($authService->getUser());

        $authService->resetState();

        $this->assertTrue($authService->attemptRememberMeLogin('Mozilla/5.0', self::IP));
        $this->assertSame($this->key, $authService->getEncryptionKey());
    }

    public function testASessionsKeyIsCheckedOncePerRequest(): void
    {
        $this->startLogin($this->user, $this->key);
        $authService = $this->authService();

        $authService->getUser();
        $authService->getUser();
        $authService->isLoggedIn();
        $this->assertCount(1, $this->userKeyQueries());

        $authService->resetState();
        $this->deleteKey();
        $this->assertNull($authService->getUser());
    }

    public function testTheKeyOfAStaleSessionIsNotHandedOut(): void
    {
        $this->startLogin($this->user, str_repeat('k', 32));

        $this->assertNull($this->authService()->getEncryptionKey());
    }

    public function testADatabaseErrorDoesNotEndTheSession(): void
    {
        $this->startLogin($this->user, $this->key);
        $this->db->query('ALTER TABLE user_keys RENAME TO away');
        $authService = $this->authService();

        try {
            $authService->getUser();
            $this->fail('The error was hidden.');
        } catch (MeekroDBException) {
        }
        $this->assertNull($authService->getEncryptionKey());

        $this->db->query('ALTER TABLE away RENAME TO user_keys');
        $authService->resetState();
        $this->assertSame($this->user->id, $authService->getUser()?->id);
    }

    public function testATokenWhoseKeyIsNotCurrentIsRevoked(): void
    {
        $this->rememberCookie($this->user, str_repeat('k', 32));
        $authService = $this->authService();

        $this->assertFalse($authService->attemptRememberMeLogin('Mozilla/5.0', self::IP));

        $this->assertSame(0, $this->rowCount('remember_tokens'));
        $this->assertSame('', $authService->cookies[array_key_last($authService->cookies)]['value']);
        $this->assertSame([], $_SESSION);
        $this->assertNull($authService->getUser());
        $this->assertSame(
            ['Remember me login refused: encryption key not current'],
            $this->logger->messages('info')
        );
    }

    public function testADatabaseErrorDoesNotRevokeTheToken(): void
    {
        $this->rememberCookie($this->user, $this->key);
        $this->db->query('DROP TABLE user_keys');
        $authService = $this->authService();

        try {
            $authService->attemptRememberMeLogin('Mozilla/5.0', self::IP);
            $this->fail('The error was hidden.');
        } catch (MeekroDBException) {
        }

        $this->assertSame([], $_SESSION);
        $this->assertSame(1, $this->rowCount('remember_tokens'));
        $this->assertNotSame('', $authService->cookies[array_key_last($authService->cookies)]['value']);
    }

    public function testADirectLoginKeepsTheCurrentKey(): void
    {
        $authService = $this->authService();
        $this->startLogin($this->user, $this->key);

        $authService->login($this->user, true);
        $this->holdCookie($authService->cookies[0]['value']);
        $_SESSION = [];
        $authService->resetState();

        $this->assertTrue($authService->attemptRememberMeLogin('Mozilla/5.0', self::IP));
        $this->assertSame($this->key, $authService->getEncryptionKey());
    }

    public function testADirectLoginWithoutTheCurrentKeyThrows(): void
    {
        $authService = $this->authService();
        $this->startLogin($this->user, str_repeat('k', 32));

        try {
            $authService->login($this->user, true);
            $this->fail('The session would have been ended by the next request.');
        } catch (UserKeyUnavailable) {
        }

        $this->assertSame([], $_SESSION);
        $this->assertNull($authService->getUser());
        $this->assertSame(0, $this->rowCount('remember_tokens'));
    }

    public function testAContainerUsesTheServiceOnlyWhenToldTo(): void
    {
        $definitions = [MeekroDB::class => $this->db, LoggerInterface::class => $this->logger];
        $default = (new ContainerBuilder())->addDefinitions($definitions)->build();
        $switchedOn = (new ContainerBuilder())->addDefinitions($definitions + [
            TracedAuthService::class => \DI\autowire()->constructorParameter('userKeys', \DI\get(UserKeyService::class)),
        ])->build();

        $this->assertStringStartsWith('$2y$', $default->get(TracedAuthService::class)->hashPassword(self::COMPOSED));

        $authService = $switchedOn->get(TracedAuthService::class);
        $this->assertTrue($authService->attemptLogin(self::EMAIL, self::COMPOSED, self::IP)['success']);
        $this->assertSame($this->key, $authService->getEncryptionKey());
    }

    private function authService(
        bool $withUserKeys = true,
        bool $requireVerifiedEmail = false
    ): CookieRecordingAuthService {
        return new CookieRecordingAuthService(
            $this->entityFactory,
            new LoginAttemptManager($this->db, $this->entityFactory),
            $this->tokens,
            $this->logger,
            $requireVerifiedEmail,
            $withUserKeys ? $this->userKeys : null
        );
    }

    private function startLogin(User $user, ?string $key): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }
        $_SESSION['auth_user_id'] = $user->id;
        $_SESSION['auth_session_created_at'] = time();
        if ($key !== null) {
            $_SESSION['auth_encryption_key'] = $key;
        }
    }

    private function rememberCookie(User $user, ?string $key): string
    {
        $issued = $this->tokens->createToken($user->id, 'Mozilla/5.0', self::IP, $key);

        return $this->holdCookie(RememberTokenManager::formatCookieValue($issued['series'], $issued['token']));
    }

    private function holdCookie(string $value): string
    {
        return $_COOKIE[RememberTokenManager::COOKIE_NAME] = $value;
    }

    private function keyFor(string $reason): ?string
    {
        if ($reason === 'deleted row') {
            $this->deleteKey();
        }
        if ($reason === 'hash without the prefix') {
            $this->user->passwordHash = self::$bcryptHash;
            $this->user->save();
        }

        return match ($reason) {
            'another key' => str_repeat('k', 32),
            'no key' => null,
            default => $this->key,
        };
    }

    private function deleteKey(): void
    {
        $this->db->query('DELETE FROM user_keys WHERE user_id = %i', $this->user->id);
    }

    private function storedHash(): string
    {
        return (string) $this->db->queryFirstField('SELECT password_hash FROM users WHERE id = %i', $this->user->id);
    }

    private function rowCount(string $table): int
    {
        return (int) $this->db->queryFirstField('SELECT COUNT(*) FROM %b', $table);
    }

    /**
     * @return list<string>
     */
    private function userKeyQueries(): array
    {
        return array_values(array_filter(
            $this->queries,
            static fn (string $query): bool => str_contains($query, 'user_keys')
        ));
    }
}
