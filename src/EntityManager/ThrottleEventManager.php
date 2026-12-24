<?php

declare(strict_types=1);

namespace CrisperCode\EntityManager;

use CrisperCode\Attribute\EntityManagerAttribute;
use CrisperCode\Entity\ThrottleEvent;
use CrisperCode\EntityFactory;
use MeekroDB;
use Psr\Log\LoggerInterface;

/**
 * Rate limits for actions other than logging in. Each kind of action is counted on its own: per IP
 * key, per subject (what the action is aimed at, typically an email address) and in total.
 *
 * Only recordIfAllowed() checks and records as one step; the separate isAllowed…() and
 * recordEvent() calls are not atomic together.
 *
 * @extends EntityManagerBase<ThrottleEvent>
 */
#[EntityManagerAttribute(entityClass: ThrottleEvent::class)]
class ThrottleEventManager extends EntityManagerBase implements EntityManagerInterface
{
    public const KIND_REGISTRATION = 'registration';
    public const KIND_VERIFICATION_RESEND = 'verification_resend';

    public const DEFAULT_MAX_EVENTS = 5;
    public const DEFAULT_WINDOW_MINUTES = 60;

    /**
     * One year. Also keeps the cutoff arithmetic far from integer overflow.
     */
    public const MAX_WINDOW_MINUTES = 525600;

    private const IP_KEY_MAX_LENGTH = 45;

    private const CLEANUP_BATCH_SIZE = 10000;

    /**
     * Named locks are server-wide and their names are capped at 64 characters, so the name is a
     * digest of the database and the kind. A connection with no default database must still get a
     * name: GET_LOCK(NULL) is an error, which would refuse every call.
     */
    private const LOCK_NAME_SQL = "CONCAT('throttle:', SHA1(CONCAT(COALESCE(DATABASE(), ''), ':', %s)))";

    private const LOCK_WAIT_SECONDS = 2;

    private const MAX_LOCK_RELEASES = 5;

    private ?LoggerInterface $logger;

    /**
     * @param LoggerInterface|null $logger Told when a request is refused for want of the lock,
     *                                     which is otherwise indistinguishable from a reached limit.
     */
    public function __construct(MeekroDB $db, EntityFactory $entityFactory, ?LoggerInterface $logger = null)
    {
        parent::__construct($db, $entityFactory);

        $this->logger = $logger;
    }

    /**
     * Records the event if every limit allows it. Act only when this returns true.
     *
     * Atomic on MySQL and MariaDB, where a per-kind named lock is held around the counts and the
     * insert; a lock not obtained within two seconds is a refusal. On SQLite and PostgreSQL no lock
     * is taken, so requests from separate processes at the same moment can overshoot a limit.
     *
     * A transaction is refused on every driver, but one opened implicitly (autocommit off, no
     * statement run yet) cannot be seen: do not use the manager on such a connection.
     *
     * A refusal is not recorded, so a limit that was reached clears one window after the oldest
     * counted event. That does not stop someone holding a subject or the total at its limit by
     * taking each place as it frees.
     *
     * Subjects are compared as trimmed, lower-cased strings: sub-addressing (user+tag@) and
     * provider-specific equivalences are not folded, so the subject limit caps mail to an address
     * string, not to a mailbox.
     *
     * @param string $kind 1 to 32 characters from a-z, 0-9, '_', '.' and '-'.
     * @param string $ipKey The client address, or a network key the caller derives from it such as
     *                      '2001:db8:1:2::/64': 1 to 45 printable ASCII characters, no spaces.
     * @param string|null $subject As submitted; null or blank for no subject limit.
     * @param int|null $maxEventsPerSubject From all IP keys together; null for the same as $maxEvents.
     * @param int|null $maxEventsTotal For the kind as a whole; null for no such limit.
     *
     * @throws \InvalidArgumentException If the kind, the IP key or the window is not valid.
     * @throws \LogicException If called inside a transaction.
     */
    public function recordIfAllowed(
        string $kind,
        string $ipKey,
        ?string $subject = null,
        int $maxEvents = self::DEFAULT_MAX_EVENTS,
        int $minutes = self::DEFAULT_WINDOW_MINUTES,
        ?int $maxEventsPerSubject = null,
        ?int $maxEventsTotal = null
    ): bool {
        $this->assertValidKind($kind);
        $this->assertValidIpKey($ipKey);
        $this->assertValidWindow($minutes);

        $subjectHash = $subject === null ? null : self::hashSubject($subject);

        return $this->withKindLock($kind, function () use (
            $kind,
            $ipKey,
            $subjectHash,
            $maxEvents,
            $minutes,
            $maxEventsPerSubject,
            $maxEventsTotal
        ): bool {
            $cutoff = $this->cutoff($minutes * 60);

            // The total is checked last, so a request refused for its IP key or subject costs no
            // more than the queries that refused it.
            if ($this->countForIpKey($kind, $ipKey, $cutoff) >= $maxEvents) {
                return false;
            }
            if (
                $subjectHash !== null
                && $this->countForSubjectHash($kind, $subjectHash, $cutoff) >= ($maxEventsPerSubject ?? $maxEvents)
            ) {
                return false;
            }
            if ($maxEventsTotal !== null && $this->countForKind($kind, $cutoff) >= $maxEventsTotal) {
                return false;
            }

            $this->insertEvent($kind, $ipKey, $subjectHash);

            return true;
        });
    }

    /**
     * Records an event without checking any limit.
     *
     * @throws \InvalidArgumentException If the kind or the IP key is not valid.
     */
    public function recordEvent(string $kind, string $ipKey, ?string $subject = null): ThrottleEvent
    {
        $this->assertValidKind($kind);
        $this->assertValidIpKey($ipKey);

        return $this->insertEvent($kind, $ipKey, $subject === null ? null : self::hashSubject($subject));
    }

    /**
     * @throws \InvalidArgumentException If the kind, the IP key or the window is not valid.
     */
    public function getRecentCount(
        string $kind,
        string $ipKey,
        int $minutes = self::DEFAULT_WINDOW_MINUTES
    ): int {
        $this->assertValidKind($kind);
        $this->assertValidIpKey($ipKey);
        $this->assertValidWindow($minutes);

        return $this->countForIpKey($kind, $ipKey, $this->cutoff($minutes * 60));
    }

    /**
     * A blank subject has no events.
     *
     * @throws \InvalidArgumentException If the kind or the window is not valid.
     */
    public function getRecentCountForSubject(
        string $kind,
        string $subject,
        int $minutes = self::DEFAULT_WINDOW_MINUTES
    ): int {
        $this->assertValidKind($kind);
        $this->assertValidWindow($minutes);

        $hash = self::hashSubject($subject);

        return $hash === null ? 0 : $this->countForSubjectHash($kind, $hash, $this->cutoff($minutes * 60));
    }

    /**
     * @throws \InvalidArgumentException If the kind or the window is not valid.
     */
    public function getRecentCountForKind(string $kind, int $minutes = self::DEFAULT_WINDOW_MINUTES): int
    {
        $this->assertValidKind($kind);
        $this->assertValidWindow($minutes);

        return $this->countForKind($kind, $this->cutoff($minutes * 60));
    }

    /**
     * @throws \InvalidArgumentException If the kind, the IP key or the window is not valid.
     */
    public function isAllowed(
        string $kind,
        string $ipKey,
        int $maxEvents = self::DEFAULT_MAX_EVENTS,
        int $minutes = self::DEFAULT_WINDOW_MINUTES
    ): bool {
        return $this->getRecentCount($kind, $ipKey, $minutes) < $maxEvents;
    }

    /**
     * @throws \InvalidArgumentException If the kind or the window is not valid.
     */
    public function isAllowedForSubject(
        string $kind,
        string $subject,
        int $maxEvents = self::DEFAULT_MAX_EVENTS,
        int $minutes = self::DEFAULT_WINDOW_MINUTES
    ): bool {
        return $this->getRecentCountForSubject($kind, $subject, $minutes) < $maxEvents;
    }

    /**
     * @throws \InvalidArgumentException If the kind or the window is not valid.
     */
    public function isAllowedForKind(
        string $kind,
        int $maxEvents,
        int $minutes = self::DEFAULT_WINDOW_MINUTES
    ): bool {
        return $this->getRecentCountForKind($kind, $minutes) < $maxEvents;
    }

    /**
     * The value stored and compared in throttle_events.subject, or null for a blank subject:
     * counting all blank submissions together would let one sender use up everyone's allowance.
     *
     * The digest is not keyed. Whoever can read the table can confirm by dictionary which
     * addresses were submitted, including ones that never registered, and from which IP key. A
     * caller that wants to prevent that passes its own keyed digest as the subject.
     */
    public static function hashSubject(string $subject): ?string
    {
        $normalised = strtolower(trim($subject));

        return $normalised === '' ? null : hash('sha256', $normalised);
    }

    /**
     * Nothing in the framework calls this: the app schedules it, or the table grows for ever. Keep
     * $olderThanHours at least as long as the longest window the app checks.
     *
     * @return int Number of events deleted.
     *
     * @throws \InvalidArgumentException Unless $olderThanHours is 1 to 8760.
     */
    public function cleanupOldEvents(int $olderThanHours = 24): int
    {
        if ($olderThanHours < 1 || $olderThanHours > intdiv(self::MAX_WINDOW_MINUTES, 60)) {
            throw new \InvalidArgumentException(
                'Throttle events can be cleaned up from 1 to ' . intdiv(self::MAX_WINDOW_MINUTES, 60) . ' hours old.'
            );
        }

        $cutoff = $this->cutoff($olderThanHours * 3600);
        $deleted = 0;

        // Batched so that a backlog is never one long delete. The ids are read first because
        // DELETE … LIMIT is not in every SQLite build and the subquery form scans the table on MariaDB 10.8.
        do {
            $ids = $this->db->queryFirstColumn(
                "SELECT id FROM throttle_events WHERE occurred_at < %s LIMIT %i",
                $cutoff,
                self::CLEANUP_BATCH_SIZE
            );
            if ($ids === []) {
                break;
            }

            $this->db->query("DELETE FROM throttle_events WHERE id IN %li", $ids);
            $deleted += (int) $this->db->affectedRows();
        } while (count($ids) === self::CLEANUP_BATCH_SIZE);

        return $deleted;
    }

    private function insertEvent(string $kind, string $ipKey, ?string $subjectHash): ThrottleEvent
    {
        /** @var ThrottleEvent $event */
        $event = $this->entityFactory->create(ThrottleEvent::class);
        $event->kind = $kind;
        $event->ipAddress = $ipKey;
        $event->subject = $subjectHash;
        $event->setOccurredAtNow();
        $event->save();

        return $event;
    }

    private function countForIpKey(string $kind, string $ipKey, string $cutoff): int
    {
        return (int) $this->db->queryFirstField(
            "SELECT COUNT(*) FROM throttle_events
             WHERE kind = %s
             AND ip_address = %s
             AND occurred_at > %s",
            $kind,
            $ipKey,
            $cutoff
        );
    }

    private function countForSubjectHash(string $kind, string $subjectHash, string $cutoff): int
    {
        return (int) $this->db->queryFirstField(
            "SELECT COUNT(*) FROM throttle_events
             WHERE kind = %s
             AND subject = %s
             AND occurred_at > %s",
            $kind,
            $subjectHash,
            $cutoff
        );
    }

    private function countForKind(string $kind, string $cutoff): int
    {
        return (int) $this->db->queryFirstField(
            "SELECT COUNT(*) FROM throttle_events
             WHERE kind = %s
             AND occurred_at > %s",
            $kind,
            $cutoff
        );
    }

    /**
     * @param \Closure(): bool $body
     */
    private function withKindLock(string $kind, \Closure $body): bool
    {
        $pdo = $this->db->get();

        // Inside a transaction the counts come from its snapshot and the insert stays invisible to
        // other connections after the lock is released, so no limit would hold.
        if ($pdo instanceof \PDO && $pdo->inTransaction()) {
            throw new \LogicException('ThrottleEventManager::recordIfAllowed() cannot run inside a transaction.');
        }

        if (!$pdo instanceof \PDO || $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'mysql') {
            return $body();
        }

        // 0 is a timeout and NULL an error. Either way the counts cannot be trusted: refuse.
        $obtained = $this->db->queryFirstField(
            'SELECT GET_LOCK(' . self::LOCK_NAME_SQL . ', %i)',
            $kind,
            self::LOCK_WAIT_SECONDS
        );
        if ((string) $obtained !== '1') {
            $this->logger?->warning('Throttle lock not obtained; the request was refused.', ['kind' => $kind]);

            return false;
        }

        try {
            return $body();
        } finally {
            // The server counts re-acquisition. A call that died inside the lock on a connection that
            // lived on left its hold behind, and one release would leave every other connection refused.
            $releases = 0;
            do {
                $this->db->queryFirstField('SELECT RELEASE_LOCK(' . self::LOCK_NAME_SQL . ')', $kind);
                $held = $this->db->queryFirstField(
                    'SELECT IS_USED_LOCK(' . self::LOCK_NAME_SQL . ') = CONNECTION_ID()',
                    $kind
                );
            } while ((string) $held === '1' && ++$releases < self::MAX_LOCK_RELEASES);
        }
    }

    /**
     * UTC, like ThrottleEvent::setOccurredAtNow(): in local time the hour repeated when clocks go
     * back would sort events out of order.
     */
    private function cutoff(int $secondsAgo): string
    {
        return gmdate('Y-m-d H:i:s', time() - $secondsAgo);
    }

    /**
     * @throws \InvalidArgumentException
     */
    private function assertValidWindow(int $minutes): void
    {
        // Without the lower bound a window of 0 would count nothing and allow everything.
        if ($minutes < 1 || $minutes > self::MAX_WINDOW_MINUTES) {
            throw new \InvalidArgumentException(
                'Throttle window must be 1 to ' . self::MAX_WINDOW_MINUTES . ' minutes.'
            );
        }
    }

    /**
     * A kind cut short on a server that truncates, or differing only in case, would be counted
     * together with another kind.
     *
     * @throws \InvalidArgumentException
     */
    private function assertValidKind(string $kind): void
    {
        if (preg_match('/^[a-z0-9_.-]{1,' . ThrottleEvent::KIND_MAX_LENGTH . '}$/D', $kind) !== 1) {
            throw new \InvalidArgumentException(
                'Throttle event kind must be 1 to ' . ThrottleEvent::KIND_MAX_LENGTH
                . " characters from a-z, 0-9, '_', '.' and '-'."
            );
        }
    }

    /**
     * Checked here so that an over-long key fails on every call, not only on the insert that
     * follows an allowed request. Spaces are out because MySQL ignores trailing ones when comparing.
     *
     * @throws \InvalidArgumentException
     */
    private function assertValidIpKey(string $ipKey): void
    {
        if (preg_match('/^[\x21-\x7E]{1,' . self::IP_KEY_MAX_LENGTH . '}$/D', $ipKey) !== 1) {
            throw new \InvalidArgumentException(
                'Throttle IP key must be 1 to ' . self::IP_KEY_MAX_LENGTH
                . ' printable ASCII characters without spaces.'
            );
        }
    }
}
