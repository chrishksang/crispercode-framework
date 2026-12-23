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
    private const SUBJECT_A = 'first@example.com';
    private const SUBJECT_B = 'second@example.com';
    private const RESEND = ThrottleEventManager::KIND_VERIFICATION_RESEND;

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

    public function testASubjectIsBlockedOnceItReachesItsLimitWhateverIpTheEventsCameFrom(): void
    {
        for ($i = 0; $i < ThrottleEventManager::DEFAULT_MAX_EVENTS; $i++) {
            $this->assertTrue($this->manager->isAllowedForSubject(self::RESEND, self::SUBJECT_A));
            // A different IP every time: no IP comes near its own limit.
            $this->manager->recordEvent(self::RESEND, "192.0.2.{$i}", self::SUBJECT_A);
        }

        $this->assertSame(
            ThrottleEventManager::DEFAULT_MAX_EVENTS,
            $this->manager->getRecentCountForSubject(self::RESEND, self::SUBJECT_A)
        );
        $this->assertFalse($this->manager->isAllowedForSubject(self::RESEND, self::SUBJECT_A));
        $this->assertTrue($this->manager->isAllowedForSubject(self::RESEND, self::SUBJECT_B));
        $this->assertTrue($this->manager->isAllowed(self::RESEND, '192.0.2.0'));
        $this->assertTrue($this->manager->isAllowed(self::RESEND, self::IP_B));
    }

    public function testAnIpIsBlockedOnceItReachesItsLimitWhateverSubjectsTheEventsWereFor(): void
    {
        for ($i = 0; $i < ThrottleEventManager::DEFAULT_MAX_EVENTS; $i++) {
            $this->assertTrue($this->manager->isAllowed(self::RESEND, self::IP_A));
            $this->manager->recordEvent(self::RESEND, self::IP_A, "user{$i}@example.com");
        }

        $this->assertSame(
            ThrottleEventManager::DEFAULT_MAX_EVENTS,
            $this->manager->getRecentCount(self::RESEND, self::IP_A)
        );
        $this->assertFalse($this->manager->isAllowed(self::RESEND, self::IP_A));
        $this->assertSame(1, $this->manager->getRecentCountForSubject(self::RESEND, 'user0@example.com'));
        $this->assertTrue($this->manager->isAllowedForSubject(self::RESEND, 'user0@example.com'));
    }

    public function testEventsWithoutASubjectCountForTheIpAndForNoSubject(): void
    {
        $event = $this->manager->recordEvent(self::RESEND, self::IP_A);
        $this->manager->recordEvent(self::RESEND, self::IP_A, null);

        $this->assertNull($event->subject);
        $this->assertSame(
            [null, null],
            $this->db->queryFirstColumn('SELECT subject FROM throttle_events ORDER BY id')
        );
        $this->assertSame(2, $this->manager->getRecentCount(self::RESEND, self::IP_A));
        $this->assertSame(0, $this->manager->getRecentCountForSubject(self::RESEND, self::SUBJECT_A));
    }

    public function testABlankSubjectIsTreatedAsNoSubject(): void
    {
        $this->manager->recordEvent(self::RESEND, self::IP_A, '');
        $this->manager->recordEvent(self::RESEND, self::IP_B, " \t ");

        $this->assertSame(
            [null, null],
            $this->db->queryFirstColumn('SELECT subject FROM throttle_events ORDER BY id')
        );
        // With nothing to count, a blank subject is never what holds a request back.
        $this->assertSame(0, $this->manager->getRecentCountForSubject(self::RESEND, ''));
        $this->assertTrue($this->manager->isAllowedForSubject(self::RESEND, '  ', 1));
    }

    public function testSubjectsDifferingOnlyInCaseOrSurroundingWhitespaceAreCountedTogether(): void
    {
        $this->manager->recordEvent(self::RESEND, self::IP_A, 'First@Example.com');
        $this->manager->recordEvent(self::RESEND, self::IP_A, "  FIRST@EXAMPLE.COM\n");
        $this->manager->recordEvent(self::RESEND, self::IP_A, self::SUBJECT_A);

        $this->assertSame(3, $this->manager->getRecentCountForSubject(self::RESEND, ' first@EXAMPLE.com '));
        $this->assertFalse($this->manager->isAllowedForSubject(self::RESEND, 'FIRST@example.COM', 3));
        $this->assertSame(
            1,
            (int) $this->db->queryFirstField('SELECT COUNT(DISTINCT subject) FROM throttle_events')
        );
        $this->assertSame(
            ThrottleEventManager::hashSubject(self::SUBJECT_A),
            ThrottleEventManager::hashSubject(" First@Example.COM\t")
        );
    }

    public function testTheSubjectIsStoredAsAHashAndNeverAsGiven(): void
    {
        $long = str_repeat('a', 500) . '@example.com';

        $event = $this->manager->recordEvent(self::RESEND, self::IP_A, self::SUBJECT_A);
        $this->manager->recordEvent(self::RESEND, self::IP_A, $long);

        $stored = $this->db->queryFirstColumn('SELECT subject FROM throttle_events ORDER BY id');
        $this->assertSame(hash('sha256', self::SUBJECT_A), $stored[0]);
        $this->assertSame($stored[0], $event->subject);
        $this->assertSame($stored[0], ThrottleEventManager::hashSubject(self::SUBJECT_A));
        // Any length of subject fits the column, and long ones stay distinct.
        $this->assertSame(ThrottleEvent::SUBJECT_LENGTH, strlen((string) $stored[1]));
        $this->assertNotSame($stored[0], $stored[1]);
        $this->assertSame(1, $this->manager->getRecentCountForSubject(self::RESEND, $long));
    }

    public function testASubjectIsCountedSeparatelyForEachKind(): void
    {
        $this->insertEvents(ThrottleEventManager::KIND_REGISTRATION, self::IP_A, 5, 5, self::SUBJECT_A);

        $this->assertFalse(
            $this->manager->isAllowedForSubject(ThrottleEventManager::KIND_REGISTRATION, self::SUBJECT_A)
        );
        $this->assertTrue($this->manager->isAllowedForSubject(self::RESEND, self::SUBJECT_A));
    }

    public function testSubjectEventsOutsideTheWindowAreNotCountedAndTheLimitCanBeChosenPerCall(): void
    {
        $this->insertEvents(self::RESEND, self::IP_A, 4, 61 * 60, self::SUBJECT_A);
        $this->insertEvents(self::RESEND, self::IP_B, 2, 20 * 60, self::SUBJECT_A);

        $this->assertSame(2, $this->manager->getRecentCountForSubject(self::RESEND, self::SUBJECT_A));
        $this->assertSame(6, $this->manager->getRecentCountForSubject(self::RESEND, self::SUBJECT_A, 120));
        $this->assertTrue($this->manager->isAllowedForSubject(self::RESEND, self::SUBJECT_A));
        $this->assertFalse($this->manager->isAllowedForSubject(self::RESEND, self::SUBJECT_A, 2));
        $this->assertTrue($this->manager->isAllowedForSubject(self::RESEND, self::SUBJECT_A, 2, 15));
    }

    public function testSchemaSyncCreatesTheSubjectColumnAndItsIndex(): void
    {
        $columns = [];
        $rows = $this->db->query(
            'SELECT name, "notnull" AS not_null FROM pragma_table_info(%s)',
            'throttle_events'
        );
        foreach ($rows as $row) {
            $columns[$row['name']] = (int) $row['not_null'];
        }

        $this->assertSame(0, $columns['subject'] ?? null);
        $this->assertSame(1, $columns['ip_address'] ?? null);
        $this->assertSame(
            ['kind', 'subject', 'occurred_at'],
            $this->db->queryFirstColumn(
                'SELECT name FROM pragma_index_info(%s)',
                'idx_throttle_event_kind_subject_time'
            )
        );
        $this->assertSame(
            ['kind', 'ip_address', 'occurred_at'],
            $this->db->queryFirstColumn('SELECT name FROM pragma_index_info(%s)', 'idx_throttle_event_kind_ip_time')
        );
    }

    public function testRecordIfAllowedRecordsTheEventAndReportsThatItWasAllowed(): void
    {
        $this->assertTrue($this->manager->recordIfAllowed(ThrottleEventManager::KIND_REGISTRATION, self::IP_A));
        $this->assertTrue($this->manager->recordIfAllowed(self::RESEND, self::IP_A, ' First@Example.com '));

        $this->assertSame(1, $this->manager->getRecentCount(ThrottleEventManager::KIND_REGISTRATION, self::IP_A));
        $this->assertSame(1, $this->manager->getRecentCount(self::RESEND, self::IP_A));
        $this->assertSame(1, $this->manager->getRecentCountForSubject(self::RESEND, self::SUBJECT_A));
    }

    public function testRecordIfAllowedAloneEnforcesTheIpLimit(): void
    {
        $results = [];
        for ($i = 0; $i < ThrottleEventManager::DEFAULT_MAX_EVENTS + 3; $i++) {
            $results[] = $this->manager->recordIfAllowed(self::RESEND, self::IP_A, "user{$i}@example.com");
        }

        $this->assertSame([true, true, true, true, true, false, false, false], $results);
        $this->assertTrue($this->manager->recordIfAllowed(self::RESEND, self::IP_B, 'user0@example.com'));
    }

    public function testRecordIfAllowedAloneEnforcesTheSubjectLimitAcrossIps(): void
    {
        $results = [];
        for ($i = 0; $i < ThrottleEventManager::DEFAULT_MAX_EVENTS + 3; $i++) {
            $results[] = $this->manager->recordIfAllowed(self::RESEND, "192.0.2.{$i}", self::SUBJECT_A);
        }

        $this->assertSame([true, true, true, true, true, false, false, false], $results);
        // The IP that was just refused for that subject may still act for another.
        $this->assertTrue($this->manager->recordIfAllowed(self::RESEND, '192.0.2.7', self::SUBJECT_B));
    }

    public function testRecordIfAllowedDoesNotRecordARefusedAttempt(): void
    {
        $this->insertEvents(self::RESEND, self::IP_A, 5, 50 * 60, self::SUBJECT_A);
        $this->insertEvents(self::RESEND, self::IP_B, 5, 50 * 60, self::SUBJECT_B);

        for ($i = 0; $i < 20; $i++) {
            // Refused for the subject, from an IP with allowance left.
            $this->assertFalse($this->manager->recordIfAllowed(self::RESEND, '192.0.2.1', self::SUBJECT_A));
            // Refused for the IP, for a subject with allowance left.
            $this->assertFalse($this->manager->recordIfAllowed(self::RESEND, self::IP_B, 'third@example.com'));
        }

        $this->assertSame(10, (int) $this->db->queryFirstField('SELECT COUNT(*) FROM throttle_events'));
        $this->assertSame(0, $this->manager->getRecentCount(self::RESEND, '192.0.2.1'));
        $this->assertSame(0, $this->manager->getRecentCountForSubject(self::RESEND, 'third@example.com'));

        // So refused requests cannot keep either limit from running out: once the old events have
        // left the window, the next request is allowed.
        $this->db->query('UPDATE throttle_events SET occurred_at = %s', date('Y-m-d H:i:s', time() - 61 * 60));

        $this->assertTrue($this->manager->recordIfAllowed(self::RESEND, self::IP_B, self::SUBJECT_A));
    }

    public function testRecordIfAllowedTakesItsOwnLimitsForTheIpAndTheSubject(): void
    {
        // Subject limit left to default to the IP limit.
        $this->assertTrue($this->manager->recordIfAllowed(self::RESEND, self::IP_A, self::SUBJECT_A, 2));
        $this->assertTrue($this->manager->recordIfAllowed(self::RESEND, self::IP_B, self::SUBJECT_A, 2));
        $this->assertFalse($this->manager->recordIfAllowed(self::RESEND, '192.0.2.1', self::SUBJECT_A, 2));

        // A looser limit for the IP than for the subject.
        $this->assertTrue($this->manager->recordIfAllowed(self::RESEND, '192.0.2.1', self::SUBJECT_A, 10, 60, 3));
        $this->assertFalse($this->manager->recordIfAllowed(self::RESEND, '192.0.2.1', self::SUBJECT_A, 10, 60, 3));
        $this->assertTrue($this->manager->recordIfAllowed(self::RESEND, '192.0.2.1', self::SUBJECT_B, 10, 60, 3));

        // The window applies to both counts.
        $this->db->query('UPDATE throttle_events SET occurred_at = %s', date('Y-m-d H:i:s', time() - 20 * 60));
        $this->assertFalse($this->manager->recordIfAllowed(self::RESEND, '192.0.2.1', self::SUBJECT_A, 10, 60, 3));
        $this->assertTrue($this->manager->recordIfAllowed(self::RESEND, '192.0.2.1', self::SUBJECT_A, 10, 15, 3));
    }

    public function testRecordIfAllowedRejectsAnInvalidKindWithoutRecording(): void
    {
        try {
            $this->manager->recordIfAllowed('Not A Kind', self::IP_A, self::SUBJECT_A);
            $this->fail('Expected an InvalidArgumentException.');
        } catch (\InvalidArgumentException) {
            $this->assertSame(0, (int) $this->db->queryFirstField('SELECT COUNT(*) FROM throttle_events'));
        }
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
    private function insertEvents(
        string $kind,
        string $ipAddress,
        int $count,
        int $secondsAgo = 5,
        ?string $subject = null
    ): void {
        for ($i = 0; $i < $count; $i++) {
            $this->db->insert('throttle_events', [
                'kind' => $kind,
                'ip_address' => $ipAddress,
                'subject' => $subject === null ? null : hash('sha256', $subject),
                'occurred_at' => date('Y-m-d H:i:s', time() - $secondsAgo),
            ]);
        }
    }
}
