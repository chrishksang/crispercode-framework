<?php

declare(strict_types=1);

namespace CrisperCode\Entity;

use CrisperCode\Attribute\Column;
use CrisperCode\Attribute\Index;

/**
 * Entity recording one rate-limited action from an IP address, optionally about a subject.
 *
 * Covers actions other than logging in, such as registering or asking for a
 * verification email again. Login attempts stay in LoginAttempt, so nothing
 * recorded here can lock anyone out of logging in, and logins do not use up
 * these limits.
 *
 * Rows are written and counted by ThrottleEventManager.
 *
 * @package CrisperCode\Entity
 */
#[Index(columns: ['kind', 'ip_address', 'occurred_at'], name: 'idx_throttle_event_kind_ip_time')]
#[Index(columns: ['kind', 'subject', 'occurred_at'], name: 'idx_throttle_event_kind_subject_time')]
#[Index(columns: ['occurred_at'], name: 'idx_throttle_event_time')]
class ThrottleEvent extends EntityBase
{
    public const TABLE_NAME = 'throttle_events';

    /**
     * Longest kind the column holds.
     */
    public const KIND_MAX_LENGTH = 32;

    /**
     * Length of a stored subject: a SHA-256 digest in hexadecimal.
     */
    public const SUBJECT_LENGTH = 64;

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
     * What the action was aimed at, e.g. the mailbox a message was requested for, or null when the
     * action has no such target. Holds ThrottleEventManager::hashSubject() of the value, never the
     * value itself.
     */
    #[Column(type: 'VARCHAR', length: self::SUBJECT_LENGTH, nullable: true)]
    public ?string $subject = null;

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
