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
use Psr\Log\LoggerInterface;
use Tests\CrisperCode\Fixtures\RecordingLogger;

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
        $this->db->query('UPDATE throttle_events SET occurred_at = %s', gmdate('Y-m-d H:i:s', time() - 61 * 60));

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
        $this->db->query('UPDATE throttle_events SET occurred_at = %s', gmdate('Y-m-d H:i:s', time() - 20 * 60));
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

    public function testTheKindCountCoversEveryIpAndSubjectOfThatKindOnly(): void
    {
        $this->insertEvents(self::RESEND, self::IP_A, 2, 5, self::SUBJECT_A);
        $this->insertEvents(self::RESEND, self::IP_B, 3);
        $this->insertEvents(self::RESEND, self::IP_B, 4, 61 * 60);
        $this->insertEvents(ThrottleEventManager::KIND_REGISTRATION, self::IP_A, 7);

        $this->assertSame(5, $this->manager->getRecentCountForKind(self::RESEND));
        $this->assertSame(9, $this->manager->getRecentCountForKind(self::RESEND, 120));
        $this->assertSame(0, $this->manager->getRecentCountForKind('password_reset'));
        $this->assertTrue($this->manager->isAllowedForKind(self::RESEND, 6));
        $this->assertFalse($this->manager->isAllowedForKind(self::RESEND, 5));
        $this->assertFalse($this->manager->isAllowedForKind(self::RESEND, 9, 120));
    }

    public function testRecordIfAllowedEnforcesTheSiteWideLimitAcrossIpsAndSubjects(): void
    {
        $results = [];
        for ($i = 0; $i < 5; $i++) {
            $results[] = $this->manager->recordIfAllowed(
                self::RESEND,
                "192.0.2.{$i}",
                "user{$i}@example.com",
                5,
                60,
                3,
                3
            );
        }

        $this->assertSame([true, true, true, false, false], $results);
        $this->assertSame(3, $this->manager->getRecentCountForKind(self::RESEND));
        // Another kind has its own total, and no total is enforced unless one is given.
        $this->assertTrue(
            $this->manager->recordIfAllowed(ThrottleEventManager::KIND_REGISTRATION, self::IP_A, null, 5, 60, null, 3)
        );
        $this->assertTrue($this->manager->recordIfAllowed(self::RESEND, self::IP_A, self::SUBJECT_A));
    }

    public function testARequestRefusedForItsIpOrSubjectIsNotCountedAgainstTheSiteWideLimit(): void
    {
        $this->insertEvents(self::RESEND, self::IP_A, 2, 5, self::SUBJECT_A);
        $statements = $this->logStatements($this->db);

        $this->assertFalse($this->manager->recordIfAllowed(self::RESEND, self::IP_A, self::SUBJECT_B, 2, 60, 2, 3));
        $this->assertFalse($this->manager->recordIfAllowed(self::RESEND, self::IP_B, self::SUBJECT_A, 2, 60, 2, 3));

        // Refused at the first count that failed: one query for the IP, two for the subject.
        $this->assertCount(3, $statements);
        $this->assertSame(2, $this->manager->getRecentCountForKind(self::RESEND));
        $this->assertTrue($this->manager->recordIfAllowed(self::RESEND, self::IP_B, self::SUBJECT_B, 2, 60, 2, 3));
        $this->assertFalse($this->manager->recordIfAllowed(self::RESEND, '192.0.2.1', 'new@example.com', 2, 60, 2, 3));
    }

    public function testSchemaSyncCreatesTheKindAndTimeIndex(): void
    {
        $this->assertSame(
            ['kind', 'occurred_at'],
            $this->db->queryFirstColumn('SELECT name FROM pragma_index_info(%s)', 'idx_throttle_event_kind_time')
        );
    }

    public function testRecordIfAllowedOnMysqlHoldsAPerKindLockAroundTheCheckAndTheInsert(): void
    {
        [$db, $manager, $statements] = $this->createManagerOnPretendMysql('1');

        $this->assertTrue($manager->recordIfAllowed(self::RESEND, self::IP_A, self::SUBJECT_A, 5, 60, 3, 30));

        $this->assertCount(7, $statements);
        $this->assertSame(
            "SELECT GET_LOCK(CONCAT('throttle:', SHA1(CONCAT(COALESCE(DATABASE(), ''), ':', ?))), ?)",
            $statements[0][0]
        );
        $this->assertSame([self::RESEND, 2], $statements[0][1]);
        foreach ([1, 2, 3] as $i) {
            $this->assertStringStartsWith('SELECT COUNT(*) FROM throttle_events', $statements[$i][0]);
        }
        $this->assertStringStartsWith('INSERT INTO', $statements[4][0]);
        $this->assertSame(
            "SELECT RELEASE_LOCK(CONCAT('throttle:', SHA1(CONCAT(COALESCE(DATABASE(), ''), ':', ?))))",
            $statements[5][0]
        );
        $this->assertSame([self::RESEND], $statements[5][1]);
        $this->assertSame(
            "SELECT IS_USED_LOCK(CONCAT('throttle:', SHA1(CONCAT(COALESCE(DATABASE(), ''), ':', ?)))) = CONNECTION_ID()",
            $statements[6][0]
        );
        $this->assertSame([self::RESEND], $statements[6][1]);
        $this->assertSame(1, (int) $db->queryFirstField('SELECT COUNT(*) FROM throttle_events'));
    }

    public function testRecordIfAllowedOnMysqlReleasesTheLockAfterARefusal(): void
    {
        [, $manager, $statements] = $this->createManagerOnPretendMysql('1');

        $this->assertFalse($manager->recordIfAllowed(self::RESEND, self::IP_A, null, 0));

        $this->assertCount(4, $statements);
        $this->assertStringStartsWith('SELECT GET_LOCK(', $statements[0][0]);
        $this->assertStringStartsWith('SELECT RELEASE_LOCK(', $statements[2][0]);
        $this->assertStringStartsWith('SELECT IS_USED_LOCK(', $statements[3][0]);
    }

    public function testRecordIfAllowedOnMysqlAlsoReleasesHoldsLeftOnTheConnectionByAnEarlierCall(): void
    {
        [, $manager, $statements] = $this->createManagerOnPretendMysql('1', 2);

        $this->assertFalse($manager->recordIfAllowed(self::RESEND, self::IP_A, null, 0));

        $this->assertSame(
            ['GET_LOCK', 'COUNT', 'RELEASE_LOCK', 'IS_USED_LOCK', 'RELEASE_LOCK', 'IS_USED_LOCK', 'RELEASE_LOCK',
                'IS_USED_LOCK'],
            $this->statementKinds($statements)
        );
    }

    public function testRecordIfAllowedOnMysqlGivesUpReleasingAfterAFewAttempts(): void
    {
        [, $manager, $statements] = $this->createManagerOnPretendMysql('1', PHP_INT_MAX);

        $this->assertTrue($manager->recordIfAllowed(self::RESEND, self::IP_A));

        $counts = array_count_values($this->statementKinds($statements));
        $this->assertSame(5, $counts['RELEASE_LOCK']);
        $this->assertSame(5, $counts['IS_USED_LOCK']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function lockNotObtainedProvider(): array
    {
        return [
            'timed out' => ['0'],
            'error' => ['NULL'],
        ];
    }

    #[DataProvider('lockNotObtainedProvider')]
    public function testRecordIfAllowedOnMysqlRefusesWithoutRecordingWhenTheLockIsNotObtained(string $lockResult): void
    {
        $logger = new RecordingLogger();
        [$db, $manager, $statements] = $this->createManagerOnPretendMysql($lockResult, 0, $logger);

        $this->assertFalse($manager->recordIfAllowed(self::RESEND, self::IP_A, self::SUBJECT_A));

        // Nothing after the failed GET_LOCK: no count, no insert, and no release of a lock not held.
        $this->assertCount(1, $statements);
        $this->assertSame(0, (int) $db->queryFirstField('SELECT COUNT(*) FROM throttle_events'));

        $this->assertCount(1, $logger->records);
        $this->assertSame('warning', $logger->records[0]['level']);
        $this->assertSame(['kind' => self::RESEND], $logger->records[0]['context']);
        $logged = json_encode($logger->records);
        $this->assertStringNotContainsString(self::IP_A, (string) $logged);
        $this->assertStringNotContainsString(self::SUBJECT_A, (string) $logged);
        $this->assertStringNotContainsString(hash('sha256', self::SUBJECT_A), (string) $logged);
    }

    public function testALockNotObtainedIsRefusedWithoutALoggerToo(): void
    {
        [, $manager] = $this->createManagerOnPretendMysql('0');

        $this->assertFalse($manager->recordIfAllowed(self::RESEND, self::IP_A));
    }

    public function testNothingIsLoggedWhenTheLockIsObtained(): void
    {
        $logger = new RecordingLogger();
        [, $manager] = $this->createManagerOnPretendMysql('1', 0, $logger);

        $this->assertTrue($manager->recordIfAllowed(self::RESEND, self::IP_A));
        $this->assertFalse($manager->recordIfAllowed(self::RESEND, self::IP_A, null, 1));

        $this->assertSame([], $logger->records);
    }

    public function testRecordIfAllowedOnMysqlReleasesTheLockWhenTheCheckThrows(): void
    {
        [$db, $manager, $statements] = $this->createManagerOnPretendMysql('1');
        $db->query('DROP TABLE throttle_events');

        $thrown = null;
        try {
            $manager->recordIfAllowed(self::RESEND, self::IP_A);
        } catch (\Throwable $e) {
            $thrown = $e;
        }

        $this->assertInstanceOf(\MeekroDBException::class, $thrown);
        $this->assertSame(['RELEASE_LOCK', 'IS_USED_LOCK'], array_slice($this->statementKinds($statements), -2));
    }

    public function testRecordIfAllowedOnMysqlRefusesToRunInsideATransaction(): void
    {
        [$db, $manager, $statements] = $this->createManagerOnPretendMysql('1');
        $db->startTransaction();
        $sent = count($statements);

        try {
            $manager->recordIfAllowed(self::RESEND, self::IP_A);
            $this->fail('Expected a LogicException.');
        } catch (\LogicException) {
            $this->assertCount($sent, $statements);
        } finally {
            $db->rollback();
        }
    }

    /**
     * @return array<string, array{\Closure(MeekroDB): mixed}>
     */
    public static function transactionStartProvider(): array
    {
        return [
            'started through MeekroDB' => [static fn (MeekroDB $db): mixed => $db->startTransaction()],
            'a raw BEGIN' => [static fn (MeekroDB $db): mixed => $db->query('BEGIN')],
        ];
    }

    /**
     * @param \Closure(MeekroDB): mixed $begin
     */
    #[DataProvider('transactionStartProvider')]
    public function testRecordIfAllowedRefusesToRunInsideATransactionOnSqliteToo(\Closure $begin): void
    {
        $begin($this->db);

        $thrown = null;
        try {
            $this->manager->recordIfAllowed(self::RESEND, self::IP_A);
        } catch (\LogicException $e) {
            $thrown = $e;
        }
        $this->db->query('ROLLBACK');

        $this->assertInstanceOf(\LogicException::class, $thrown);
        $this->assertSame(0, (int) $this->db->queryFirstField('SELECT COUNT(*) FROM throttle_events'));
        $this->assertTrue($this->manager->recordIfAllowed(self::RESEND, self::IP_A));
    }

    public function testRecordIfAllowedOnSqliteTakesNoLock(): void
    {
        $statements = $this->logStatements($this->db);

        $this->assertTrue($this->manager->recordIfAllowed(self::RESEND, self::IP_A));

        foreach ($statements as [$query]) {
            $this->assertStringNotContainsString('_LOCK', $query);
        }
    }

    /**
     * @return array<string, array{int}>
     */
    public static function invalidWindowProvider(): array
    {
        return [
            'zero' => [0],
            'negative' => [-1],
            'over a year' => [525601],
            'overflowing' => [PHP_INT_MAX],
        ];
    }

    #[DataProvider('invalidWindowProvider')]
    public function testAWindowOutsideOneMinuteToOneYearIsRejectedByEveryMethodThatTakesOne(int $minutes): void
    {
        $calls = [
            fn (): mixed => $this->manager->recordIfAllowed(self::RESEND, self::IP_A, self::SUBJECT_A, 5, $minutes),
            fn (): mixed => $this->manager->getRecentCount(self::RESEND, self::IP_A, $minutes),
            fn (): mixed => $this->manager->getRecentCountForSubject(self::RESEND, self::SUBJECT_A, $minutes),
            fn (): mixed => $this->manager->getRecentCountForSubject(self::RESEND, '', $minutes),
            fn (): mixed => $this->manager->getRecentCountForKind(self::RESEND, $minutes),
            fn (): mixed => $this->manager->isAllowed(self::RESEND, self::IP_A, 5, $minutes),
            fn (): mixed => $this->manager->isAllowedForSubject(self::RESEND, self::SUBJECT_A, 5, $minutes),
            fn (): mixed => $this->manager->isAllowedForKind(self::RESEND, 5, $minutes),
        ];

        foreach ($calls as $i => $call) {
            try {
                $call();
                $this->fail("Call {$i} accepted a window of {$minutes} minutes.");
            } catch (\InvalidArgumentException) {
            }
        }

        $this->assertSame(0, (int) $this->db->queryFirstField('SELECT COUNT(*) FROM throttle_events'));
    }

    public function testTheShortestAndLongestWindowsAreAccepted(): void
    {
        $this->insertEvents(self::RESEND, self::IP_A, 1, 30);
        $this->insertEvents(self::RESEND, self::IP_A, 1, 364 * 86400);

        $this->assertSame(1, $this->manager->getRecentCount(self::RESEND, self::IP_A, 1));
        $this->assertSame(2, $this->manager->getRecentCount(self::RESEND, self::IP_A, 525600));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidIpKeyProvider(): array
    {
        return [
            'empty' => [''],
            'too long for the column' => [str_repeat('a', 46)],
            'space' => ['203.0.113.10 '],
            'line break' => ["203.0.113.10\n"],
            'not ASCII' => ["203.0.113.1\u{0660}"],
        ];
    }

    #[DataProvider('invalidIpKeyProvider')]
    public function testAnIpKeyTheColumnCouldNotStoreAndCompareExactlyIsRejectedBeforeAnyQuery(string $ipKey): void
    {
        $statements = $this->logStatements($this->db);
        $calls = [
            fn (): mixed => $this->manager->recordIfAllowed(self::RESEND, $ipKey, self::SUBJECT_A),
            fn (): mixed => $this->manager->recordEvent(self::RESEND, $ipKey),
            fn (): mixed => $this->manager->getRecentCount(self::RESEND, $ipKey),
            fn (): mixed => $this->manager->isAllowed(self::RESEND, $ipKey),
        ];

        foreach ($calls as $i => $call) {
            try {
                $call();
                $this->fail("Call {$i} accepted the IP key.");
            } catch (\InvalidArgumentException) {
            }
        }

        $this->assertCount(0, $statements);
    }

    public function testANetworkKeyAndTheLongestIpKeyAreAccepted(): void
    {
        $network = '2001:db8:1:2::/64';
        $longest = str_repeat('f', 45);

        $this->assertTrue($this->manager->recordIfAllowed(self::RESEND, $network, null, 1));
        $this->assertFalse($this->manager->recordIfAllowed(self::RESEND, $network, null, 1));
        $this->assertTrue($this->manager->recordIfAllowed(self::RESEND, $longest, null, 1));
        $this->assertSame(1, $this->manager->getRecentCount(self::RESEND, $longest));
    }

    /**
     * @return array<string, array{string|null}>
     */
    public static function noSubjectProvider(): array
    {
        return [
            'null' => [null],
            'empty' => [''],
            'whitespace' => [" \t "],
        ];
    }

    #[DataProvider('noSubjectProvider')]
    public function testRecordIfAllowedAppliesNoSubjectLimitToAMissingOrBlankSubject(?string $subject): void
    {
        $this->assertTrue($this->manager->recordIfAllowed(self::RESEND, self::IP_A, $subject, 5, 60, 0));
        $this->assertTrue($this->manager->recordIfAllowed(self::RESEND, self::IP_A, $subject, 5, 60, 1));
        $this->assertTrue($this->manager->recordIfAllowed(self::RESEND, self::IP_A, $subject, 5, 60, 1));

        $this->assertSame(
            [null, null, null],
            $this->db->queryFirstColumn('SELECT subject FROM throttle_events ORDER BY id')
        );
    }

    public function testAnEventExactlyOneWindowOldIsNotCounted(): void
    {
        $counts = $this->atOneSecond(function (int $now): array {
            $this->db->query('DELETE FROM throttle_events');
            foreach ([3600, 3599] as $age) {
                $this->db->insert('throttle_events', [
                    'kind' => self::RESEND,
                    'ip_address' => self::IP_A,
                    'subject' => hash('sha256', self::SUBJECT_A),
                    'occurred_at' => gmdate('Y-m-d H:i:s', $now - $age),
                ]);
            }

            return [
                $this->manager->getRecentCount(self::RESEND, self::IP_A),
                $this->manager->getRecentCountForSubject(self::RESEND, self::SUBJECT_A),
                $this->manager->getRecentCountForKind(self::RESEND),
            ];
        });

        $this->assertSame([1, 1, 1], $counts);
    }

    public function testCleanupKeepsAnEventExactlyAtTheCutoffAndRemovesOneASecondOlder(): void
    {
        $remaining = $this->atOneSecond(function (int $now): array {
            $this->db->query('DELETE FROM throttle_events');
            foreach ([7201, 7200] as $age) {
                $this->db->insert('throttle_events', [
                    'kind' => self::RESEND,
                    'ip_address' => self::IP_A,
                    'occurred_at' => gmdate('Y-m-d H:i:s', $now - $age),
                ]);
            }

            return [
                $this->manager->cleanupOldEvents(2),
                $this->db->queryFirstColumn('SELECT occurred_at FROM throttle_events'),
                gmdate('Y-m-d H:i:s', $now - 7200),
            ];
        });

        $this->assertSame(1, $remaining[0]);
        $this->assertSame([$remaining[2]], $remaining[1]);
    }

    public function testEventsAreStoredAndCountedInUtcWhateverTheDefaultTimezone(): void
    {
        $timezone = date_default_timezone_get();
        date_default_timezone_set('Asia/Tokyo');

        try {
            $this->manager->recordEvent(self::RESEND, self::IP_A, self::SUBJECT_A);
            $stored = (string) $this->db->queryFirstField('SELECT occurred_at FROM throttle_events');
            $this->insertEvents(self::RESEND, self::IP_A, 1, 59 * 60, self::SUBJECT_A);
            $this->insertEvents(self::RESEND, self::IP_A, 1, 61 * 60, self::SUBJECT_A);

            $this->assertEqualsWithDelta(time(), strtotime($stored . ' UTC'), 5);
            $this->assertSame(2, $this->manager->getRecentCount(self::RESEND, self::IP_A));
            $this->assertSame(2, $this->manager->getRecentCountForSubject(self::RESEND, self::SUBJECT_A));
            $this->assertSame(2, $this->manager->getRecentCountForKind(self::RESEND));
            $this->insertEvents(self::RESEND, self::IP_A, 1, 2 * 3600 + 60);
            $this->assertSame(1, $this->manager->cleanupOldEvents(2));
        } finally {
            date_default_timezone_set($timezone);
        }
    }

    /**
     * @return array<string, array{int}>
     */
    public static function invalidCleanupAgeProvider(): array
    {
        return [
            'zero' => [0],
            'negative' => [-1],
            'over a year' => [8761],
            'overflowing' => [PHP_INT_MAX],
        ];
    }

    #[DataProvider('invalidCleanupAgeProvider')]
    public function testCleanupRejectsAnAgeOutsideOneHourToOneYearAndDeletesNothing(int $hours): void
    {
        $this->insertEvents(self::RESEND, self::IP_A, 2);
        $this->insertEvents(self::RESEND, self::IP_A, 2, 400 * 86400);

        try {
            $this->manager->cleanupOldEvents($hours);
            $this->fail('Expected an InvalidArgumentException.');
        } catch (\InvalidArgumentException) {
            $this->assertSame(4, (int) $this->db->queryFirstField('SELECT COUNT(*) FROM throttle_events'));
        }
    }

    public function testCleanupDeletesInBoundedBatchesAndReturnsTheTotal(): void
    {
        $this->db->query(
            'INSERT INTO throttle_events (kind, ip_address, occurred_at)
             WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < 20001)
             SELECT %s, %s, %s FROM n',
            self::RESEND,
            self::IP_A,
            gmdate('Y-m-d H:i:s', time() - 25 * 3600)
        );
        $this->insertEvents(self::RESEND, self::IP_A, 2);
        $statements = $this->logStatements($this->db);

        $this->assertSame(20001, $this->manager->cleanupOldEvents());

        // Each batch is picked by its ids first: a delete with the pick as a subquery scans the
        // whole table on MariaDB 10.8.
        $this->assertSame(
            ['SELECT id', 'DELETE', 'SELECT id', 'DELETE', 'SELECT id', 'DELETE'],
            $this->statementKinds($statements)
        );
        foreach ($statements as [$query]) {
            $this->assertSame(1, preg_match_all('/\b(SELECT|DELETE)\b/', $query));
        }
        $this->assertSame(2, (int) $this->db->queryFirstField('SELECT COUNT(*) FROM throttle_events'));
    }

    /**
     * Runs $read until it starts and ends within one clock second, so a row can sit exactly on a cutoff.
     *
     * @template T
     * @param \Closure(int): T $read
     * @return T
     */
    private function atOneSecond(\Closure $read): mixed
    {
        do {
            $now = time();
            $result = $read($now);
        } while (time() !== $now);

        return $result;
    }

    /**
     * Records every statement sent to $db from now on, as [query, params].
     *
     * @return \ArrayObject<int, array{string, list<mixed>}>
     */
    private function logStatements(MeekroDB $db): \ArrayObject
    {
        /** @var \ArrayObject<int, array{string, list<mixed>}> $statements */
        $statements = new \ArrayObject();
        $db->addHook('pre_run', function (array $args) use ($statements): void {
            $statements[] = [trim((string) $args['query']), array_values($args['params'])];
        });

        return $statements;
    }

    /**
     * @param \ArrayObject<int, array{string, list<mixed>}> $statements
     * @return list<string> What each statement was, in the order sent.
     */
    private function statementKinds(\ArrayObject $statements): array
    {
        $kinds = [];
        foreach ($statements as [$query]) {
            preg_match('/IS_USED_LOCK|RELEASE_LOCK|GET_LOCK|COUNT|INSERT|DELETE|SELECT id/', $query, $match);
            $kinds[] = $match[0] ?? $query;
        }

        return $kinds;
    }

    /**
     * A manager on SQLite whose connection reports the mysql driver, with GET_LOCK() answering
     * $lockResult: the locking path cannot otherwise run without a MySQL server. IS_USED_LOCK()
     * reports the connection as still holding the lock for the first $staleHolds checks. The third
     * item collects every statement as the manager sent it, as [query, params].
     *
     * @return array{MeekroDB, ThrottleEventManager, \ArrayObject<int, array{string, list<mixed>}>}
     */
    private function createManagerOnPretendMysql(
        string $lockResult,
        int $staleHolds = 0,
        ?LoggerInterface $logger = null
    ): array {
        $pdo = new class ('sqlite::memory:') extends \PDO {
            public bool $reportMysql = false;

            public function getAttribute(int $attribute): mixed
            {
                return $this->reportMysql && $attribute === \PDO::ATTR_DRIVER_NAME
                    ? 'mysql'
                    : parent::getAttribute($attribute);
            }
        };
        $pdo->setAttribute(\PDO::ATTR_STRINGIFY_FETCHES, true);

        $db = new MeekroDB('sqlite::memory:', '', '');
        $db->internal_pdo = $pdo;
        $db->db_type = 'sqlite';
        // An idle connection is replaced on the next query, which would discard the stand-in.
        $db->reconnect_after = 0;

        $schemaManager = new SchemaManager($db);
        $schemaManager->setQuiet(true);
        $schemaManager->syncTable(ThrottleEvent::class);
        $pdo->reportMysql = true;

        /** @var \ArrayObject<int, array{string, list<mixed>}> $statements */
        $statements = new \ArrayObject();
        $db->addHook('pre_run', function (array $args) use ($lockResult, $statements, &$staleHolds): ?array {
            $statements[] = [trim((string) $args['query']), array_values($args['params'])];
            if (str_contains((string) $args['query'], 'IS_USED_LOCK(')) {
                return [$staleHolds-- > 0 ? 'SELECT 1' : 'SELECT NULL', []];
            }
            if (str_contains((string) $args['query'], 'GET_LOCK(')) {
                return ["SELECT {$lockResult}", []];
            }

            return str_contains((string) $args['query'], 'RELEASE_LOCK(') ? ['SELECT 1', []] : null;
        });

        return [$db, new ThrottleEventManager($db, new EntityFactory($db), $logger), $statements];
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
                'occurred_at' => gmdate('Y-m-d H:i:s', time() - $secondsAgo),
            ]);
        }
    }
}
