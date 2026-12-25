<?php

declare(strict_types=1);

namespace Tests\CrisperCode\EntityManager;

use CrisperCode\Database\SchemaManager;
use CrisperCode\Entity\LoginAttempt;
use CrisperCode\EntityFactory;
use CrisperCode\EntityManager\LoginAttemptManager;
use MeekroDB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\TestCase;

/**
 * Tests for LoginAttemptManager, against a real SQLite database: what is being
 * tested is which rows each query counts or deletes, and a mocked connection
 * cannot answer that.
 *
 * The base thresholds (5/10/20 failures for a 1/5/30 minute lockout) are
 * written out here. The email-scope thresholds are derived from
 * LoginAttemptManager::EMAIL_SCOPE_MULTIPLIER, so these tests hold for any
 * value of it.
 */
class LoginAttemptManagerTest extends TestCase
{
    private const EMAIL_A = 'first@example.com';
    private const EMAIL_B = 'second@example.com';
    private const IP_A = '203.0.113.10';
    private const IP_B = '198.51.100.20';

    private const TIER_1_SECONDS = 60;
    private const TIER_2_SECONDS = 300;
    private const TIER_3_SECONDS = 1800;

    private MeekroDB $db;
    private LoginAttemptManager $manager;

    protected function setUp(): void
    {
        if (!isSQLiteAvailable()) {
            $this->markTestSkipped('SQLite PDO extension not available');
        }

        $this->db = createTestDatabase();

        $schemaManager = new SchemaManager($this->db);
        $schemaManager->setQuiet(true);
        $schemaManager->syncTable(LoginAttempt::class);

        $this->manager = new LoginAttemptManager($this->db, new EntityFactory($this->db));
    }

    public function testRecordAttemptStoresTheAttempt(): void
    {
        $attempt = $this->manager->recordAttempt(self::EMAIL_A, self::IP_A, false);

        $this->assertGreaterThan(0, $attempt->id);

        $rows = $this->db->query('SELECT * FROM login_attempts');
        $this->assertCount(1, $rows);
        $this->assertSame(self::EMAIL_A, $rows[0]['email']);
        $this->assertSame(self::IP_A, $rows[0]['ip_address']);
        $this->assertSame(0, (int) $rows[0]['successful']);
        $this->assertEqualsWithDelta(time(), strtotime((string) $rows[0]['attempted_at']), 5);
    }

    #[IgnoreDeprecations]
    public function testEveryMethodCountsAnIpv6ClientByItsNetwork(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->manager->recordAttempt("target{$i}@example.com", "2001:db8:1:2::{$i}", false);
        }

        $this->assertSame(
            ['2001:db8:1:2::/64'],
            $this->db->queryFirstColumn('SELECT DISTINCT ip_address FROM login_attempts')
        );
        // Another host in the network, and the network key itself.
        foreach (['2001:db8:1:2:ffff::9', '2001:db8:1:2::/64'] as $ip) {
            $this->assertGreaterThan(0, $this->manager->getLockoutSecondsRemaining('new@example.com', $ip));
            $this->assertFalse($this->manager->isLoginAllowed('new@example.com', $ip));
            $this->assertSame(5, $this->manager->getRecentFailedCount('new@example.com', $ip));
            $this->assertSame(5, $this->manager->getRecentRegistrationCount($ip));
            $this->assertFalse($this->manager->isRegistrationAllowed($ip));
        }
        $this->assertTrue($this->manager->isLoginAllowed('new@example.com', '2001:db8:1:3::1'));

        $this->manager->clearFailedAttempts('target1@example.com', '2001:db8:1:2::ffff');

        $this->assertSame(4, $this->manager->getRecentFailedCount('new@example.com', '2001:db8:1:2::1'));
    }

    public function testEmailIsNormalizedToLowercase(): void
    {
        $attempt = $this->manager->recordAttempt('  TEST@Example.COM ', self::IP_A, true);

        $this->assertSame('test@example.com', $attempt->email);
        $this->assertSame(
            'test@example.com',
            $this->db->queryFirstField('SELECT email FROM login_attempts')
        );
        $this->assertSame(1, (int) $this->db->queryFirstField('SELECT successful FROM login_attempts'));
    }

    public function testGetRecentFailedCountCountsFailuresForTheEmailOrTheIp(): void
    {
        $this->insertAttempts(self::EMAIL_A, self::IP_A, 2);
        $this->insertAttempts(self::EMAIL_A, self::IP_B, 1);
        $this->insertAttempts(self::EMAIL_B, self::IP_A, 1);
        // Not counted: a success, a failure outside the window, an unrelated email and IP.
        $this->insertAttempts(self::EMAIL_A, self::IP_A, 1, 5, true);
        $this->insertAttempts(self::EMAIL_A, self::IP_A, 1, 2 * 3600);
        $this->insertAttempts(self::EMAIL_B, self::IP_B, 1);

        $this->assertSame(4, $this->manager->getRecentFailedCount(strtoupper(self::EMAIL_A), self::IP_A, 60));
    }

    public function testGetLockoutSecondsReturnsZeroWhenNotLocked(): void
    {
        $this->assertSame(0, $this->manager->getLockoutSecondsRemaining(self::EMAIL_A, self::IP_A));

        $this->insertAttempts(self::EMAIL_A, self::IP_A, 4);

        $this->assertSame(0, $this->manager->getLockoutSecondsRemaining(self::EMAIL_A, self::IP_A));
    }

    public function testIsLoginAllowedReturnsTrueWhenNoLockout(): void
    {
        $this->insertAttempts(self::EMAIL_A, self::IP_A, 4);
        // Successful logins never count towards a lockout.
        $this->insertAttempts(self::EMAIL_A, self::IP_A, 30, 5, true);

        $this->assertTrue($this->manager->isLoginAllowed(self::EMAIL_A, self::IP_A));
    }

    public function testIsLoginAllowedReturnsFalseWhenLockedOut(): void
    {
        $this->insertAttempts(self::EMAIL_A, self::IP_A, 5);

        $this->assertFalse($this->manager->isLoginAllowed(self::EMAIL_A, self::IP_A));
        // The stored email is lower case; the lookup has to normalise the same way.
        $this->assertFalse($this->manager->isLoginAllowed(' ' . strtoupper(self::EMAIL_A), self::IP_A));
    }

    /**
     * @return array<string, array{int, int, int}> failures, lockout must exceed, lockout must not exceed
     */
    public static function tierProvider(): array
    {
        return [
            '5 failures: 1 minute' => [5, 0, self::TIER_1_SECONDS],
            '9 failures: still 1 minute' => [9, 0, self::TIER_1_SECONDS],
            '10 failures: 5 minutes' => [10, self::TIER_1_SECONDS, self::TIER_2_SECONDS],
            '19 failures: still 5 minutes' => [19, self::TIER_1_SECONDS, self::TIER_2_SECONDS],
            '20 failures: 30 minutes' => [20, self::TIER_2_SECONDS, self::TIER_3_SECONDS],
        ];
    }

    #[DataProvider('tierProvider')]
    public function testLockoutEscalatesWithTheNumberOfFailuresForTheSameEmailAndIp(
        int $failures,
        int $moreThan,
        int $atMost
    ): void {
        $this->insertAttempts(self::EMAIL_A, self::IP_A, $failures);

        $this->assertLockoutBetween($moreThan, $atMost, self::EMAIL_A, self::IP_A);
    }

    #[DataProvider('tierProvider')]
    public function testLockoutEscalatesForAnIpAcrossDifferentEmails(int $failures, int $moreThan, int $atMost): void
    {
        for ($i = 0; $i < $failures; $i++) {
            $this->insertAttempts("target{$i}@example.com", self::IP_A, 1);
        }

        // An email this IP has not tried yet is still blocked from this IP...
        $this->assertLockoutBetween($moreThan, $atMost, 'untried@example.com', self::IP_A);
        // ...but none of those accounts is blocked for its owner elsewhere.
        $this->assertSame(0, $this->manager->getLockoutSecondsRemaining('target0@example.com', self::IP_B));
    }

    public function testFailuresOutsideATiersWindowDoNotCountTowardsIt(): void
    {
        // Five failures two minutes ago: the 1 minute tier has expired and no other tier is reached.
        $this->insertAttempts(self::EMAIL_A, self::IP_A, 5, 120);
        $this->assertSame(0, $this->manager->getLockoutSecondsRemaining(self::EMAIL_A, self::IP_A));

        // Ten failures two minutes ago: about three of the five minutes are left.
        $this->insertAttempts(self::EMAIL_A, self::IP_A, 5, 120);
        $remaining = $this->manager->getLockoutSecondsRemaining(self::EMAIL_A, self::IP_A);
        $this->assertEqualsWithDelta(self::TIER_2_SECONDS - 120, $remaining, 5);
    }

    public function testOlderFailuresDoNotCombineWithRecentOnesToReachTheFirstTier(): void
    {
        // The first tier is five failures within one minute. Four of these are ten minutes old.
        $this->insertAttempts(self::EMAIL_A, self::IP_A, 4, 600);
        $this->insertAttempts(self::EMAIL_A, self::IP_A, 1, 5);

        $this->assertSame(0, $this->manager->getLockoutSecondsRemaining(self::EMAIL_A, self::IP_A));
    }

    public function testOlderFailuresDoNotCombineWithRecentOnesToReachTheSecondTier(): void
    {
        // The second tier is ten failures within five minutes. Nine of these are twenty minutes old.
        $this->insertAttempts(self::EMAIL_A, self::IP_A, 9, 1200);
        $this->insertAttempts(self::EMAIL_A, self::IP_A, 1, 0);

        $this->assertSame(0, $this->manager->getLockoutSecondsRemaining(self::EMAIL_A, self::IP_A));
    }

    public function testFailuresOfDifferentAgesInsideATiersWindowCountTogether(): void
    {
        // Five within the last minute, of different ages: the first tier, running from the newest.
        $this->insertAttempts(self::EMAIL_A, self::IP_A, 4, 40);
        $this->insertAttempts(self::EMAIL_A, self::IP_A, 1, 5);

        $remaining = $this->manager->getLockoutSecondsRemaining(self::EMAIL_A, self::IP_A);
        $this->assertEqualsWithDelta(self::TIER_1_SECONDS - 5, $remaining, 5);

        // Five more, four minutes old: ten within five minutes, but still only five within one. The
        // second tier applies, and the failures older than the first tier's window do not hide it.
        $this->insertAttempts(self::EMAIL_A, self::IP_A, 5, 240);

        $remaining = $this->manager->getLockoutSecondsRemaining(self::EMAIL_A, self::IP_A);
        $this->assertEqualsWithDelta(self::TIER_2_SECONDS - 5, $remaining, 5);
    }

    public function testLockoutEndsOnceTheWindowHasPassed(): void
    {
        $this->insertAttempts(self::EMAIL_A, self::IP_A, 10, self::TIER_2_SECONDS + 30);
        $this->assertSame(0, $this->manager->getLockoutSecondsRemaining(self::EMAIL_A, self::IP_A));

        $this->insertAttempts(self::EMAIL_B, self::IP_B, 20, self::TIER_3_SECONDS + 30);
        $this->assertSame(0, $this->manager->getLockoutSecondsRemaining(self::EMAIL_B, self::IP_B));
    }

    public function testLockoutRunsFromTheMostRecentFailure(): void
    {
        $this->insertAttempts(self::EMAIL_A, self::IP_A, 19, 600);
        $this->insertAttempts(self::EMAIL_A, self::IP_A, 1, 100);

        $remaining = $this->manager->getLockoutSecondsRemaining(self::EMAIL_A, self::IP_A);

        $this->assertEqualsWithDelta(self::TIER_3_SECONDS - 100, $remaining, 5);
    }

    public function testFailuresFromAnotherIpBelowTheEmailThresholdDoNotLockTheEmailElsewhere(): void
    {
        $this->insertAttempts(self::EMAIL_A, self::IP_A, 5 * LoginAttemptManager::EMAIL_SCOPE_MULTIPLIER - 1);

        // One short of the email-scope threshold: the account's owner, elsewhere, is not locked out.
        $this->assertSame(0, $this->manager->getLockoutSecondsRemaining(self::EMAIL_A, self::IP_B));
    }

    #[DataProvider('tierProvider')]
    public function testFailuresFromOtherIpsLockTheEmailEverywhereAtTheEmailScopeThresholds(
        int $failures,
        int $moreThan,
        int $atMost
    ): void {
        $this->insertAttempts(
            self::EMAIL_A,
            self::IP_A,
            $failures * LoginAttemptManager::EMAIL_SCOPE_MULTIPLIER
        );

        $this->assertLockoutBetween($moreThan, $atMost, self::EMAIL_A, self::IP_B);
    }

    public function testEmailScopeCountsFailuresFromEveryIp(): void
    {
        $perIp = 4;
        $needed = 5 * LoginAttemptManager::EMAIL_SCOPE_MULTIPLIER;
        for ($i = 0; $i * $perIp < $needed; $i++) {
            // Four per IP: no single IP reaches its own threshold.
            $this->insertAttempts(self::EMAIL_A, "192.0.2.{$i}", $perIp);
        }

        $this->assertLockoutBetween(0, self::TIER_1_SECONDS, self::EMAIL_A, self::IP_B);
        $this->assertSame(0, $this->manager->getLockoutSecondsRemaining(self::EMAIL_B, self::IP_B));
    }

    public function testTheLongestLockoutAcrossScopesWins(): void
    {
        // Pair scope for EMAIL_A from IP_A: 5 failures 30 seconds ago, about 30 seconds left.
        $this->insertAttempts(self::EMAIL_A, self::IP_A, 5, 30);
        // IP scope for IP_A: 10 failures in all, the latest 10 seconds ago, about 290 seconds left.
        $this->insertAttempts(self::EMAIL_B, self::IP_A, 5, 10);

        $remaining = $this->manager->getLockoutSecondsRemaining(self::EMAIL_A, self::IP_A);

        $this->assertEqualsWithDelta(self::TIER_2_SECONDS - 10, $remaining, 5);
    }

    public function testClearFailedAttemptsRemovesOnlyRowsMatchingBothEmailAndIp(): void
    {
        $this->insertAttempts(self::EMAIL_A, self::IP_A, 3);
        $this->insertAttempts(self::EMAIL_A, self::IP_B, 2);
        $this->insertAttempts(self::EMAIL_B, self::IP_A, 4);
        $this->insertAttempts(self::EMAIL_B, self::IP_B, 1);
        $this->insertAttempts(self::EMAIL_A, self::IP_A, 1, 5, true);

        $this->manager->clearFailedAttempts(' ' . strtoupper(self::EMAIL_A), self::IP_A);

        $this->assertSame(0, $this->countRows(self::EMAIL_A, self::IP_A, false));
        $this->assertSame(1, $this->countRows(self::EMAIL_A, self::IP_A, true));
        $this->assertSame(2, $this->countRows(self::EMAIL_A, self::IP_B, false));
        $this->assertSame(4, $this->countRows(self::EMAIL_B, self::IP_A, false));
        $this->assertSame(1, $this->countRows(self::EMAIL_B, self::IP_B, false));
    }

    public function testSuccessfulLoginForOneEmailDoesNotClearAnotherEmailsFailuresFromTheSameIp(): void
    {
        $this->insertAttempts(self::EMAIL_A, self::IP_A, 4);

        // What AuthService::attemptLogin does when someone else logs in correctly from that IP.
        $this->manager->recordAttempt(self::EMAIL_B, self::IP_A, true);
        $this->manager->clearFailedAttempts(self::EMAIL_B, self::IP_A);

        $this->assertSame(4, $this->countRows(self::EMAIL_A, self::IP_A, false));

        $this->manager->recordAttempt(self::EMAIL_A, self::IP_A, false);

        $this->assertFalse($this->manager->isLoginAllowed(self::EMAIL_A, self::IP_A));
    }

    public function testMistypingThenSucceedingThenMistypingAgainDoesNotLockTheUser(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->manager->recordAttempt(self::EMAIL_A, self::IP_A, false);
        }
        $this->manager->recordAttempt(self::EMAIL_A, self::IP_A, true);
        $this->manager->clearFailedAttempts(self::EMAIL_A, self::IP_A);
        for ($i = 0; $i < 3; $i++) {
            $this->manager->recordAttempt(self::EMAIL_A, self::IP_A, false);
        }

        $this->assertTrue($this->manager->isLoginAllowed(self::EMAIL_A, self::IP_A));
    }

    #[IgnoreDeprecations]
    public function testRegistrationIsBlockedAfterFiveAttemptsFromAnIp(): void
    {
        $this->insertAttempts(self::EMAIL_A, self::IP_A, 4);
        $this->assertTrue($this->manager->isRegistrationAllowed(self::IP_A));

        $this->insertAttempts(self::EMAIL_B, self::IP_A, 1);

        $this->assertSame(5, $this->manager->getRecentRegistrationCount(self::IP_A));
        $this->assertFalse($this->manager->isRegistrationAllowed(self::IP_A));
        $this->assertTrue($this->manager->isRegistrationAllowed(self::IP_B));
    }

    #[IgnoreDeprecations]
    public function testLegacyRegistrationCountStillCountsEveryAttemptFromTheIp(): void
    {
        // Successes and failures both count.
        $this->insertAttempts(self::EMAIL_A, self::IP_A, 3, 5, true);
        $this->insertAttempts(self::EMAIL_B, self::IP_A, 2);
        $this->insertAttempts(self::EMAIL_B, self::IP_A, 4, 2 * 3600);

        $this->assertSame(5, $this->manager->getRecentRegistrationCount(self::IP_A));
        $this->assertSame(9, $this->manager->getRecentRegistrationCount(self::IP_A, 180));
        $this->assertFalse($this->manager->isRegistrationAllowed(self::IP_A));
    }

    #[IgnoreDeprecations]
    public function testLoginAttemptMethodsNeedNoTableOtherThanLoginAttempts(): void
    {
        // An app that upgrades the code before syncing its schema must still be able to log users in.
        $tables = $this->db->queryFirstColumn("SELECT name FROM sqlite_master WHERE type = 'table'");
        $this->assertSame(['login_attempts'], array_values(array_diff($tables, ['sqlite_sequence'])));

        $this->manager->recordAttempt(self::EMAIL_A, self::IP_A, false);
        $this->manager->recordAttempt(self::EMAIL_A, self::IP_A, true);
        $this->manager->clearFailedAttempts(self::EMAIL_A, self::IP_A);

        $this->assertTrue($this->manager->isLoginAllowed(self::EMAIL_A, self::IP_A));
        $this->assertTrue($this->manager->isRegistrationAllowed(self::IP_A));
        $this->assertSame(0, $this->manager->getRecentFailedCount(self::EMAIL_A, self::IP_A));
        $this->assertSame(0, $this->manager->cleanupOldAttempts());
    }

    public function testSchemaSyncAddsTheIpLedIndexToAnExistingTableAndKeepsItsRows(): void
    {
        // The table as created before the index existed, with rows in it.
        $db = createTestDatabase();
        $db->query(
            'CREATE TABLE `login_attempts` (`email` VARCHAR(255) NOT NULL, `ip_address` VARCHAR(45) NOT NULL, '
            . '`successful` TINYINT NOT NULL DEFAULT 0, `attempted_at` DATETIME NOT NULL, '
            . '`id` INTEGER NOT NULL PRIMARY KEY AUTOINCREMENT)'
        );
        $db->query('CREATE INDEX `idx_login_attempt_email_ip` ON `login_attempts` (`email`, `ip_address`)');
        $db->query('CREATE INDEX `idx_login_attempt_time` ON `login_attempts` (`attempted_at`)');
        for ($i = 0; $i < 5; $i++) {
            $db->insert('login_attempts', [
                'email' => "target{$i}@example.com",
                'ip_address' => self::IP_A,
                'successful' => 0,
                'attempted_at' => date('Y-m-d H:i:s', time() - 5),
            ]);
        }

        $schemaManager = new SchemaManager($db);
        $schemaManager->setQuiet(true);
        $schemaManager->syncTable(LoginAttempt::class);

        $this->assertSame(
            ['ip_address', 'attempted_at'],
            $db->queryFirstColumn('SELECT name FROM pragma_index_info(%s)', 'idx_login_attempt_ip_time')
        );
        $this->assertSame(5, (int) $db->queryFirstField('SELECT COUNT(*) FROM login_attempts'));

        $manager = new LoginAttemptManager($db, new EntityFactory($db));
        $this->assertFalse($manager->isLoginAllowed('untried@example.com', self::IP_A));
    }

    public function testCleanupOldAttemptsRemovesOnlyOldRowsAndReturnsTheirCount(): void
    {
        $this->insertAttempts(self::EMAIL_A, self::IP_A, 3, 25 * 3600);
        $this->insertAttempts(self::EMAIL_A, self::IP_A, 1, 25 * 3600, true);
        $this->insertAttempts(self::EMAIL_A, self::IP_A, 2, 3600);

        $deleted = $this->manager->cleanupOldAttempts(24);

        $this->assertSame(4, $deleted);
        $this->assertSame(2, (int) $this->db->queryFirstField('SELECT COUNT(*) FROM login_attempts'));
    }

    /**
     * Inserts attempts directly, so their age can be chosen without sleeping.
     */
    private function insertAttempts(
        string $email,
        string $ipAddress,
        int $count,
        int $secondsAgo = 5,
        bool $successful = false
    ): void {
        for ($i = 0; $i < $count; $i++) {
            $this->db->insert('login_attempts', [
                'email' => $email,
                'ip_address' => $ipAddress,
                'successful' => $successful ? 1 : 0,
                'attempted_at' => date('Y-m-d H:i:s', time() - $secondsAgo),
            ]);
        }
    }

    private function countRows(string $email, string $ipAddress, bool $successful): int
    {
        return (int) $this->db->queryFirstField(
            'SELECT COUNT(*) FROM login_attempts WHERE email = %s AND ip_address = %s AND successful = %i',
            $email,
            $ipAddress,
            $successful ? 1 : 0
        );
    }

    private function assertLockoutBetween(int $moreThan, int $atMost, string $email, string $ipAddress): void
    {
        $remaining = $this->manager->getLockoutSecondsRemaining($email, $ipAddress);

        $this->assertGreaterThan($moreThan, $remaining);
        $this->assertLessThanOrEqual($atMost, $remaining);
    }
}
