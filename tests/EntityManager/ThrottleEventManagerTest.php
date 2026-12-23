<?php

declare(strict_types=1);

namespace Tests\CrisperCode\EntityManager;

use CrisperCode\Database\SchemaManager;
use CrisperCode\Entity\LoginAttempt;
use CrisperCode\Entity\ThrottleEvent;
use CrisperCode\EntityFactory;
use CrisperCode\EntityManager\LoginAttemptManager;
use CrisperCode\EntityManager\ThrottleEventManager;
use MeekroDB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tests for ThrottleEventManager, against a real SQLite database with the
 * login attempts table alongside: the point is which rows each limit counts.
 */
class ThrottleEventManagerTest extends TestCase
{
    private const IP_A = '203.0.113.10';
    private const IP_B = '198.51.100.20';

    private MeekroDB $db;
    private ThrottleEventManager $manager;
    private LoginAttemptManager $loginAttemptManager;

    protected function setUp(): void
    {
        if (!isSQLiteAvailable()) {
            $this->markTestSkipped('SQLite PDO extension not available');
        }

        $this->db = createTestDatabase();

        $schemaManager = new SchemaManager($this->db);
        $schemaManager->setQuiet(true);
        $schemaManager->syncTable(ThrottleEvent::class);
        $schemaManager->syncTable(LoginAttempt::class);

        $entityFactory = new EntityFactory($this->db);
        $this->manager = new ThrottleEventManager($this->db, $entityFactory);
        $this->loginAttemptManager = new LoginAttemptManager($this->db, $entityFactory);
    }

    public function testRecordEventStoresTheEvent(): void
    {
        $event = $this->manager->recordEvent(ThrottleEventManager::KIND_REGISTRATION, self::IP_A);

        $this->assertGreaterThan(0, $event->id);

        $rows = $this->db->query('SELECT * FROM throttle_events');
        $this->assertCount(1, $rows);
        $this->assertSame('registration', $rows[0]['kind']);
        $this->assertSame(self::IP_A, $rows[0]['ip_address']);
        $this->assertEqualsWithDelta(time(), strtotime((string) $rows[0]['occurred_at']), 5);
    }

    public function testNothingIsThrottledBeforeAnyEvent(): void
    {
        $this->assertSame(0, $this->manager->getRecentCount(ThrottleEventManager::KIND_REGISTRATION, self::IP_A));
        $this->assertTrue($this->manager->isAllowed(ThrottleEventManager::KIND_REGISTRATION, self::IP_A));
    }

    public function testRegistrationThrottleIgnoresLoginSuccessesAndFailures(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->loginAttemptManager->recordAttempt('user@example.com', self::IP_A, true);
            $this->loginAttemptManager->recordAttempt('user@example.com', self::IP_A, false);
        }

        $this->assertSame(0, $this->manager->getRecentCount(ThrottleEventManager::KIND_REGISTRATION, self::IP_A));
        $this->assertTrue($this->manager->isAllowed(ThrottleEventManager::KIND_REGISTRATION, self::IP_A));
        $this->assertTrue($this->manager->isAllowed(ThrottleEventManager::KIND_VERIFICATION_RESEND, self::IP_A));
    }

    public function testAnIpIsBlockedOnceItReachesTheDefaultLimit(): void
    {
        for ($i = 0; $i < ThrottleEventManager::DEFAULT_MAX_EVENTS - 1; $i++) {
            $this->manager->recordEvent(ThrottleEventManager::KIND_REGISTRATION, self::IP_A);
        }
        $this->assertTrue($this->manager->isAllowed(ThrottleEventManager::KIND_REGISTRATION, self::IP_A));

        $this->manager->recordEvent(ThrottleEventManager::KIND_REGISTRATION, self::IP_A);

        $this->assertFalse($this->manager->isAllowed(ThrottleEventManager::KIND_REGISTRATION, self::IP_A));
        $this->assertTrue($this->manager->isAllowed(ThrottleEventManager::KIND_REGISTRATION, self::IP_B));
    }

    public function testEachKindIsCountedOnlyAgainstItsOwnLimit(): void
    {
        $this->insertEvents(ThrottleEventManager::KIND_REGISTRATION, self::IP_A, 5);
        $this->insertEvents(ThrottleEventManager::KIND_VERIFICATION_RESEND, self::IP_A, 2);

        $this->assertSame(5, $this->manager->getRecentCount(ThrottleEventManager::KIND_REGISTRATION, self::IP_A));
        $this->assertSame(
            2,
            $this->manager->getRecentCount(ThrottleEventManager::KIND_VERIFICATION_RESEND, self::IP_A)
        );
        $this->assertFalse($this->manager->isAllowed(ThrottleEventManager::KIND_REGISTRATION, self::IP_A));
        $this->assertTrue($this->manager->isAllowed(ThrottleEventManager::KIND_VERIFICATION_RESEND, self::IP_A));

        $this->insertEvents(ThrottleEventManager::KIND_VERIFICATION_RESEND, self::IP_A, 3);

        $this->assertFalse($this->manager->isAllowed(ThrottleEventManager::KIND_VERIFICATION_RESEND, self::IP_A));
        $this->assertSame(5, $this->manager->getRecentCount(ThrottleEventManager::KIND_REGISTRATION, self::IP_A));
    }

    public function testEventsOutsideTheWindowAreNotCounted(): void
    {
        $this->insertEvents(ThrottleEventManager::KIND_REGISTRATION, self::IP_A, 5, 61 * 60);
        $this->insertEvents(ThrottleEventManager::KIND_REGISTRATION, self::IP_A, 2, 59 * 60);

        $this->assertSame(2, $this->manager->getRecentCount(ThrottleEventManager::KIND_REGISTRATION, self::IP_A));
        $this->assertTrue($this->manager->isAllowed(ThrottleEventManager::KIND_REGISTRATION, self::IP_A));
        $this->assertSame(
            7,
            $this->manager->getRecentCount(ThrottleEventManager::KIND_REGISTRATION, self::IP_A, 120)
        );
    }

    public function testLimitAndWindowCanBeChosenPerCall(): void
    {
        $this->insertEvents('password_reset', self::IP_A, 3, 20 * 60);

        $this->assertTrue($this->manager->isAllowed('password_reset', self::IP_A));
        $this->assertFalse($this->manager->isAllowed('password_reset', self::IP_A, 3));
        $this->assertTrue($this->manager->isAllowed('password_reset', self::IP_A, 3, 15));
    }

    public function testThrottleEventsDoNotAffectLoginLockoutOrTheLegacyRegistrationCount(): void
    {
        $this->insertEvents(ThrottleEventManager::KIND_REGISTRATION, self::IP_A, 30);
        $this->insertEvents(ThrottleEventManager::KIND_VERIFICATION_RESEND, self::IP_A, 30);

        $this->assertSame(0, $this->loginAttemptManager->getLockoutSecondsRemaining('user@example.com', self::IP_A));
        $this->assertSame(0, $this->loginAttemptManager->getRecentRegistrationCount(self::IP_A));
        $this->assertTrue($this->loginAttemptManager->isRegistrationAllowed(self::IP_A));
    }

    public function testCleanupOldEventsRemovesOnlyOldRowsAndReturnsTheirCount(): void
    {
        $this->insertEvents(ThrottleEventManager::KIND_REGISTRATION, self::IP_A, 3, 25 * 3600);
        $this->insertEvents(ThrottleEventManager::KIND_VERIFICATION_RESEND, self::IP_B, 1, 25 * 3600);
        $this->insertEvents(ThrottleEventManager::KIND_REGISTRATION, self::IP_A, 2, 3600);

        $deleted = $this->manager->cleanupOldEvents(24);

        $this->assertSame(4, $deleted);
        $this->assertSame(2, (int) $this->db->queryFirstField('SELECT COUNT(*) FROM throttle_events'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidKindProvider(): array
    {
        return [
            'empty' => [''],
            'too long for the column' => [str_repeat('a', 33)],
            'upper case' => ['Registration'],
            'whitespace' => ['password reset'],
        ];
    }

    #[DataProvider('invalidKindProvider')]
    public function testKindsThatWouldNotStoreAndCompareExactlyAreRejected(string $kind): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->manager->recordEvent($kind, self::IP_A);
    }

    #[DataProvider('invalidKindProvider')]
    public function testInvalidKindsAreRejectedWhenCounting(string $kind): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->manager->isAllowed($kind, self::IP_A);
    }

    /**
     * Inserts events directly, so their age can be chosen without sleeping.
     */
    private function insertEvents(string $kind, string $ipAddress, int $count, int $secondsAgo = 5): void
    {
        for ($i = 0; $i < $count; $i++) {
            $this->db->insert('throttle_events', [
                'kind' => $kind,
                'ip_address' => $ipAddress,
                'occurred_at' => date('Y-m-d H:i:s', time() - $secondsAgo),
            ]);
        }
    }
}
