<?php

declare(strict_types=1);

namespace CrisperCode\EntityManager;

use CrisperCode\Attribute\EntityManagerAttribute;
use CrisperCode\Entity\ThrottleEvent;

/**
 * Manager for per-IP rate limiting of actions other than logging in.
 *
 * Each kind of action is counted on its own. The caller checks isAllowed()
 * before acting and calls recordEvent() for every request it lets through,
 * whether or not the action then succeeds.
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
     * Default limit: this many events of one kind per IP...
     */
    public const DEFAULT_MAX_EVENTS = 5;

    /**
     * ...within this many minutes.
     */
    public const DEFAULT_WINDOW_MINUTES = 60;

    /**
     * Records one event of a kind from an IP address.
     *
     * @param string $kind One of the KIND_* constants, or an app-defined kind: 1 to 32 characters
     *                     from a-z, 0-9, '_', '.' and '-'.
     * @param string $ipAddress The client IP address.
     * @return ThrottleEvent The recorded event.
     *
     * @throws \InvalidArgumentException If the kind is not valid.
     */
    public function recordEvent(string $kind, string $ipAddress): ThrottleEvent
    {
        $this->assertValidKind($kind);

        /** @var ThrottleEvent $event */
        $event = $this->entityFactory->create(ThrottleEvent::class);
        $event->kind = $kind;
        $event->ipAddress = $ipAddress;
        $event->setOccurredAtNow();
        $event->save();

        return $event;
    }

    /**
     * Gets the count of recent events of a kind from an IP address.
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

        $cutoff = date('Y-m-d H:i:s', time() - ($minutes * 60));

        return (int) $this->db->queryFirstField(
            "SELECT COUNT(*) FROM throttle_events
             WHERE kind = %s
             AND ip_address = %s
             AND occurred_at > %s",
            $kind,
            $ipAddress,
            $cutoff
        );
    }

    /**
     * Checks if another event of a kind is allowed from this IP address.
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
     * Removes old events from the database.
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
