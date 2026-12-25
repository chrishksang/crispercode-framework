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
 * Only recordIfAllowed() checks and records atomically.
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

    private const CLEANUP_BATCH_SIZE = 10000;

    /**
     * Lock names are server-wide and at most 64 characters, hence a digest of database and kind.
     * COALESCE because GET_LOCK(NULL) is an error, which would refuse every call.
     */
    private const LOCK_NAME_SQL = "CONCAT('throttle:', SHA1(CONCAT(COALESCE(DATABASE(), ''), ':', %s)))";

    private const LOCK_WAIT_SECONDS = 2;

    private const MAX_LOCK_RELEASES = 5;

    /**
     * @param LoggerInterface|null $logger Warned when a request is refused because the lock was not obtained.
     */
    public function __construct(
        MeekroDB $db,
        EntityFactory $entityFactory,
        private ?LoggerInterface $logger = null
    ) {
        parent::__construct($db, $entityFactory);
    }

    /**
     * Records the event if every limit allows it. Act only when this returns true.
     *
     * Atomic on MySQL and MariaDB, under a per-kind named lock; failing to get it within two seconds is
     * a refusal. Other drivers take no lock, so simultaneous requests can overshoot a limit.
     *
     * Do not use on a connection with autocommit off: a transaction it opens implicitly is not
     * detected until a statement has run.
     *
     * Refusals are not recorded, so they do not prolong a limit.
     *
     * @param string $kind 1 to 32 characters from a-z, 0-9, '_', '.' and '-'.
     * @param string $ipKey From IpAddressHelper::rateLimitKey(). Any 1 to 45 printable ASCII characters
     *                      without spaces are accepted.
     * @param string|null $subject Null or blank for no subject limit. If the action looks up an account by
     *                             email, pass the account's stored email: see hashSubject().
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

        $subjectHash = self::hashSubject($subject);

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

        return $this->insertEvent($kind, $ipKey, self::hashSubject($subject));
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
     * Null for a blank subject: counting blanks together would let one sender use up everyone's allowance.
     *
     * Only trimmed and lower-cased, while MySQL matches 'víctim@' to the account 'victim@': an action that
     * looks up an account must count under the email stored for it, or each spelling gets its own limit.
     *
     * The digest is unkeyed, so anyone who can read the table can test guessed addresses against it. To
     * prevent that, normalise the address the same way and pass a keyed hexadecimal digest of it.
     */
    public static function hashSubject(?string $subject): ?string
    {
        $normalised = strtolower(trim($subject ?? ''));

        return $normalised === '' ? null : hash('sha256', $normalised);
    }

    /**
     * The app must schedule this. Keep $olderThanHours at least as long as the longest window it checks.
     *
     * @return int Number of events deleted.
     *
     * @throws \InvalidArgumentException Unless $olderThanHours is 1 to 8760.
     */
    public function cleanupOldEvents(int $olderThanHours = 24): int
    {
        $maxHours = intdiv(self::MAX_WINDOW_MINUTES, 60);
        if ($olderThanHours < 1 || $olderThanHours > $maxHours) {
            throw new \InvalidArgumentException(
                "Throttle events can be cleaned up from 1 to {$maxHours} hours old."
            );
        }

        $cutoff = $this->cutoff($olderThanHours * 3600);
        $deleted = 0;

        // Batched so a backlog is never one long delete. Ids are read first: some SQLite builds lack
        // DELETE … LIMIT, and MariaDB 10.8 scans the table for the subquery form.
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
        if ($pdo->inTransaction()) {
            throw new \LogicException('ThrottleEventManager::recordIfAllowed() cannot run inside a transaction.');
        }

        if ($pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'mysql') {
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
            for ($i = 0; $i < self::MAX_LOCK_RELEASES; $i++) {
                $this->db->queryFirstField('SELECT RELEASE_LOCK(' . self::LOCK_NAME_SQL . ')', $kind);
                $held = $this->db->queryFirstField(
                    'SELECT IS_USED_LOCK(' . self::LOCK_NAME_SQL . ') = CONNECTION_ID()',
                    $kind
                );
                if ((string) $held !== '1') {
                    break;
                }
            }
        }
    }

    /**
     * UTC, to match ThrottleEvent::setOccurredAtNow().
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
     * Truncation or case-insensitive comparison would count two kinds as one.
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
     * Checked on every call, or an over-long key would fail only on insert. No spaces: MySQL ignores
     * trailing ones when comparing.
     *
     * @throws \InvalidArgumentException
     */
    private function assertValidIpKey(string $ipKey): void
    {
        if (preg_match('/^[\x21-\x7E]{1,' . ThrottleEvent::IP_KEY_MAX_LENGTH . '}$/D', $ipKey) !== 1) {
            throw new \InvalidArgumentException(
                'Throttle IP key must be 1 to ' . ThrottleEvent::IP_KEY_MAX_LENGTH
                . ' printable ASCII characters without spaces.'
            );
        }
    }
}
