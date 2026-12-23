<?php

declare(strict_types=1);

namespace CrisperCode\EntityManager;

use CrisperCode\Attribute\EntityManagerAttribute;
use CrisperCode\Entity\ThrottleEvent;

/**
 * Manager for rate limiting actions other than logging in, such as registering or asking for a
 * verification email again.
 *
 * Each kind of action is counted on its own, in two independent ways:
 *  - per IP address: every event of the kind from that address;
 *  - per subject, when the caller names one: every event of the kind for that subject, whatever
 *    address it came from. The subject is what the action is aimed at, typically the email address
 *    a message would be sent to. Without it, a sender who changes address gets the per-IP allowance
 *    again each time, against the same mailbox.
 *
 * Call recordIfAllowed() before acting: it checks both limits and records the event in one step.
 * isAllowed(), isAllowedForSubject() and recordEvent() remain for callers that need the steps
 * apart; such a caller must record every request it lets through, whether or not the action then
 * succeeds, or the limit never takes effect.
 *
 * Subjects are compared after trimming and lower-casing (ASCII), the same way login attempts
 * treat emails, and stored only as an unkeyed SHA-256 digest; see hashSubject().
 *
 * Deployment: unlike the login path, which never touches this table, every method here reads or
 * writes throttle_events and throws until that table exists. An app release whose handlers start
 * calling this manager must run schema:sync before, or as part of, going live.
 *
 * Nothing removes old rows automatically; see cleanupOldEvents().
 *
 * @extends EntityManagerBase<ThrottleEvent>
 * @package CrisperCode\EntityManager
 */
#[EntityManagerAttribute(entityClass: ThrottleEvent::class)]
class ThrottleEventManager extends EntityManagerBase implements EntityManagerInterface
{
    /**
     * A registration form submission.
     */
    public const KIND_REGISTRATION = 'registration';

    /**
     * A request to send the email verification message again.
     */
    public const KIND_VERIFICATION_RESEND = 'verification_resend';

    /**
     * Default limit: this many events of one kind per IP, and per subject...
     */
    public const DEFAULT_MAX_EVENTS = 5;

    /**
     * ...within this many minutes.
     */
    public const DEFAULT_WINDOW_MINUTES = 60;

    /**
     * Records the event if both the IP address and, when given, the subject are within their limits.
     *
     * This is the call for a request handler: act only when it returns true.
     *
     * A refused attempt is not recorded. If it were, anyone could keep a subject at its limit for
     * good by continuing to ask on its behalf, so the owner of a mailbox could be kept from ever
     * receiving their own verification email; with refusals uncounted, a limit that has been
     * reached always clears once its window has passed, however many requests were turned away in
     * between. A refusal sends nothing, so not counting it gives the sender nothing either.
     *
     * The check and the insert are separate statements. Requests arriving at the same moment can
     * each pass the check before any is recorded, so a limit can be overshot by about the number of
     * simultaneous requests.
     *
     * @param string $kind One of the KIND_* constants, or an app-defined kind: 1 to 32 characters
     *                     from a-z, 0-9, '_', '.' and '-'.
     * @param string $ipAddress The client IP address.
     * @param string|null $subject What the action is aimed at, e.g. the email address as submitted;
     *                             null or blank to limit by IP address only.
     * @param int $maxEvents Events allowed from the IP address within the window.
     * @param int $minutes Length of the window (in minutes), for both limits.
     * @param int|null $maxEventsPerSubject Events allowed for the subject within the window, from
     *                                      all addresses together; null for the same as $maxEvents.
     * @return bool True if the event was allowed and has been recorded; false if it was refused.
     *
     * @throws \InvalidArgumentException If the kind is not valid.
     */
    public function recordIfAllowed(
        string $kind,
        string $ipAddress,
        ?string $subject = null,
        int $maxEvents = self::DEFAULT_MAX_EVENTS,
        int $minutes = self::DEFAULT_WINDOW_MINUTES,
        ?int $maxEventsPerSubject = null
    ): bool {
        if (!$this->isAllowed($kind, $ipAddress, $maxEvents, $minutes)) {
            return false;
        }

        if (
            $subject !== null
            && !$this->isAllowedForSubject($kind, $subject, $maxEventsPerSubject ?? $maxEvents, $minutes)
        ) {
            return false;
        }

        $this->recordEvent($kind, $ipAddress, $subject);

        return true;
    }

    /**
     * Records one event of a kind from an IP address, without checking any limit.
     *
     * @param string $kind One of the KIND_* constants, or an app-defined kind: 1 to 32 characters
     *                     from a-z, 0-9, '_', '.' and '-'.
     * @param string $ipAddress The client IP address.
     * @param string|null $subject What the action is aimed at, as submitted; it is normalised and
     *                             hashed before being stored. Null or blank for none.
     * @return ThrottleEvent The recorded event.
     *
     * @throws \InvalidArgumentException If the kind is not valid.
     */
    public function recordEvent(string $kind, string $ipAddress, ?string $subject = null): ThrottleEvent
    {
        $this->assertValidKind($kind);

        /** @var ThrottleEvent $event */
        $event = $this->entityFactory->create(ThrottleEvent::class);
        $event->kind = $kind;
        $event->ipAddress = $ipAddress;
        $event->subject = $subject === null ? null : self::hashSubject($subject);
        $event->setOccurredAtNow();
        $event->save();

        return $event;
    }

    /**
     * Gets the count of recent events of a kind from an IP address, for any subject or none.
     *
     * @param string $kind The kind of event to count.
     * @param string $ipAddress The IP address to check.
     * @param int $minutes How far back to look (in minutes).
     * @return int The number of events.
     *
     * @throws \InvalidArgumentException If the kind is not valid.
     */
    public function getRecentCount(
        string $kind,
        string $ipAddress,
        int $minutes = self::DEFAULT_WINDOW_MINUTES
    ): int {
        $this->assertValidKind($kind);

        return (int) $this->db->queryFirstField(
            "SELECT COUNT(*) FROM throttle_events
             WHERE kind = %s
             AND ip_address = %s
             AND occurred_at > %s",
            $kind,
            $ipAddress,
            $this->windowStart($minutes)
        );
    }

    /**
     * Gets the count of recent events of a kind for a subject, from any IP address.
     *
     * @param string $kind The kind of event to count.
     * @param string $subject The subject to check, as submitted. A blank subject has no events.
     * @param int $minutes How far back to look (in minutes).
     * @return int The number of events.
     *
     * @throws \InvalidArgumentException If the kind is not valid.
     */
    public function getRecentCountForSubject(
        string $kind,
        string $subject,
        int $minutes = self::DEFAULT_WINDOW_MINUTES
    ): int {
        $this->assertValidKind($kind);

        $hash = self::hashSubject($subject);
        if ($hash === null) {
            return 0;
        }

        return (int) $this->db->queryFirstField(
            "SELECT COUNT(*) FROM throttle_events
             WHERE kind = %s
             AND subject = %s
             AND occurred_at > %s",
            $kind,
            $hash,
            $this->windowStart($minutes)
        );
    }

    /**
     * Checks if another event of a kind is allowed from this IP address.
     *
     * Says nothing about any subject; see isAllowedForSubject(), or recordIfAllowed() for both.
     *
     * @param string $kind The kind of event to check.
     * @param string $ipAddress The IP address to check.
     * @param int $maxEvents Events allowed within the window.
     * @param int $minutes Length of the window (in minutes).
     * @return bool True if fewer than $maxEvents were recorded within the window.
     *
     * @throws \InvalidArgumentException If the kind is not valid.
     */
    public function isAllowed(
        string $kind,
        string $ipAddress,
        int $maxEvents = self::DEFAULT_MAX_EVENTS,
        int $minutes = self::DEFAULT_WINDOW_MINUTES
    ): bool {
        return $this->getRecentCount($kind, $ipAddress, $minutes) < $maxEvents;
    }

    /**
     * Checks if another event of a kind is allowed for this subject, counting every IP address.
     *
     * @param string $kind The kind of event to check.
     * @param string $subject The subject to check, as submitted. A blank subject is always allowed.
     * @param int $maxEvents Events allowed within the window.
     * @param int $minutes Length of the window (in minutes).
     * @return bool True if fewer than $maxEvents were recorded within the window.
     *
     * @throws \InvalidArgumentException If the kind is not valid.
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
     * Turns a subject into the value stored and compared in throttle_events.subject.
     *
     * The subject is trimmed and lower-cased (ASCII letters only, as strtolower() does), so the
     * spellings of an email address that AuthService treats as one account are counted together.
     * A subject that is blank after trimming gives null: there is nothing to protect, and counting
     * all blank submissions together would let one sender block everyone else's.
     *
     * The digest is plain SHA-256. It is there so that a subject of any length fits the column and
     * compares exactly, and so that the table does not keep a readable list of every address
     * submitted, including ones that never registered. It is deliberately not keyed: a key would be
     * new required configuration, and losing or changing it would silently reset every limit. That
     * means it is not a secret either. Someone who can read the table can test guessed addresses
     * against it, which gives them nothing an app's users table does not. An app that needs more
     * can pass its own keyed digest as the subject.
     *
     * @param string $subject The subject as submitted.
     * @return string|null 64 hexadecimal characters, or null for a blank subject.
     */
    public static function hashSubject(string $subject): ?string
    {
        $normalised = strtolower(trim($subject));

        return $normalised === '' ? null : hash('sha256', $normalised);
    }

    /**
     * Removes old events from the database.
     *
     * Nothing in the framework calls this: the app has to schedule it (a cron or queue job), or the
     * table grows by one row per allowed request for ever. Keep $olderThanHours at least as long as
     * the longest window the app checks, or events are forgotten before their limit has expired.
     *
     * @param int $olderThanHours Remove events older than this many hours.
     * @return int Number of records deleted.
     */
    public function cleanupOldEvents(int $olderThanHours = 24): int
    {
        $cutoff = date('Y-m-d H:i:s', time() - ($olderThanHours * 3600));

        $this->db->query(
            "DELETE FROM throttle_events WHERE occurred_at < %s",
            $cutoff
        );

        return $this->db->affectedRows();
    }

    private function windowStart(int $minutes): string
    {
        return date('Y-m-d H:i:s', time() - ($minutes * 60));
    }

    /**
     * Rejects kinds the column could not store and compare exactly: one cut short on a server that
     * truncates, or differing only in case, would be counted together with another kind.
     *
     * @throws \InvalidArgumentException If the kind is not valid.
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
}
