<?php

declare(strict_types=1);

namespace CrisperCode\Entity;

use CrisperCode\Attribute\Column;
use CrisperCode\Attribute\Index;

/**
 * One rate-limited action other than a login. Kept apart from LoginAttempt so that nothing recorded
 * here can lock anyone out of logging in, and logins do not use up these limits.
 */
#[Index(columns: ['kind', 'ip_address', 'occurred_at'], name: 'idx_throttle_event_kind_ip_time')]
#[Index(columns: ['kind', 'subject', 'occurred_at'], name: 'idx_throttle_event_kind_subject_time')]
#[Index(columns: ['kind', 'occurred_at'], name: 'idx_throttle_event_kind_time')]
#[Index(columns: ['occurred_at'], name: 'idx_throttle_event_time')]
class ThrottleEvent extends EntityBase
{
    public const TABLE_NAME = 'throttle_events';

    public const KIND_MAX_LENGTH = 32;

    /**
     * A SHA-256 digest in hexadecimal.
     */
    public const SUBJECT_LENGTH = 64;

    #[Column(type: 'VARCHAR', length: self::KIND_MAX_LENGTH)]
    public string $kind;

    /**
     * An address, or a network key the caller chose to count by, such as an IPv6 /64.
     */
    #[Column(type: 'VARCHAR', length: 45)]
    public string $ipAddress;

    /**
     * ThrottleEventManager::hashSubject() of what the action was aimed at, never the value itself.
     */
    #[Column(type: 'VARCHAR', length: self::SUBJECT_LENGTH, nullable: true)]
    public ?string $subject = null;

    /**
     * UTC, so that the hour repeated when local clocks go back cannot put events out of order.
     */
    #[Column(type: 'DATETIME')]
    public string $occurredAt;

    public function setOccurredAtNow(): void
    {
        $this->occurredAt = gmdate('Y-m-d H:i:s');
    }
}
