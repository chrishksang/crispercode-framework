<?php

declare(strict_types=1);

namespace CrisperCode\Entity;

use CrisperCode\Attribute\Column;
use CrisperCode\Attribute\Index;

/**
 * Entity recording one rate-limited action from an IP address.
 *
 * Covers actions other than logging in, such as registering or asking for a
 * verification email again. Login attempts stay in LoginAttempt, so nothing
 * recorded here can lock anyone out of logging in, and logins do not use up
 * these limits.
 *
 * @package CrisperCode\Entity
 */
#[Index(columns: ['kind', 'ip_address', 'occurred_at'], name: 'idx_throttle_event_kind_ip_time')]
#[Index(columns: ['occurred_at'], name: 'idx_throttle_event_time')]
class ThrottleEvent extends EntityBase
{
    public const TABLE_NAME = 'throttle_events';

    /**
     * Longest kind the column holds.
     */
    public const KIND_MAX_LENGTH = 32;

    /**
     * Which action this was, e.g. 'registration'. Each kind has its own count.
     */
    #[Column(type: 'VARCHAR', length: self::KIND_MAX_LENGTH)]
    public string $kind;

    /**
     * Client IP address.
     */
    #[Column(type: 'VARCHAR', length: 45)]
    public string $ipAddress;

    /**
     * Timestamp of the event.
     */
    #[Column(type: 'DATETIME')]
    public string $occurredAt;

    /**
     * Sets the event timestamp to current time.
     */
    public function setOccurredAtNow(): void
    {
        $this->occurredAt = date('Y-m-d H:i:s');
    }
}
