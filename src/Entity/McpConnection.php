<?php

declare(strict_types=1);

namespace CrisperCode\Entity;

use CrisperCode\Attribute\Column;
use CrisperCode\Attribute\Index;

/**
 * An AI assistant or agent that a user lets call the app's MCP tools as them, with a personal key.
 *
 * All times are UTC.
 */
#[Index(columns: ['token_hash'], name: 'idx_mcp_connection_token', unique: true)]
#[Index(columns: ['user_id'], name: 'idx_mcp_connection_user')]
class McpConnection extends EntityBase
{
    public const TABLE_NAME = 'mcp_connections';

    public const NAME_MAX_LENGTH = 100;
    public const SCOPES_MAX_LENGTH = 255;

    #[Column(type: 'INT')]
    public int $userId;

    /**
     * What the user calls it, such as "Claude".
     */
    #[Column(type: 'VARCHAR', length: self::NAME_MAX_LENGTH)]
    public string $name;

    /**
     * A hash of the key, never the key itself.
     */
    #[Column(type: 'VARCHAR', length: 64)]
    public string $tokenHash;

    /**
     * The end of the key, so that the user can tell their keys apart.
     */
    #[Column(type: 'VARCHAR', length: 8)]
    public string $keyHint;

    /**
     * Separated by spaces. Read it with scopeList().
     */
    #[Column(type: 'VARCHAR', length: self::SCOPES_MAX_LENGTH)]
    public string $scopes;

    #[Column(type: 'DATETIME')]
    public string $createdAt;

    /**
     * Null if it never expires.
     */
    #[Column(type: 'DATETIME', nullable: true)]
    public ?string $expiresAt = null;

    /**
     * Accurate to about a minute.
     */
    #[Column(type: 'DATETIME', nullable: true)]
    public ?string $lastUsedAt = null;

    #[Column(type: 'DATETIME', nullable: true)]
    public ?string $revokedAt = null;

    /**
     * @return list<string>
     */
    public function scopeList(): array
    {
        return $this->scopes === '' ? [] : explode(' ', $this->scopes);
    }

    public function hasScope(string $scope): bool
    {
        return in_array($scope, $this->scopeList(), true);
    }

    public function isActive(): bool
    {
        return $this->inactiveReason() === null;
    }

    /**
     * @return 'revoked'|'expired'|null Null if it is active.
     */
    public function inactiveReason(): ?string
    {
        return match (true) {
            $this->revokedAt !== null => 'revoked',
            $this->expiresAt !== null && $this->expiresAt <= gmdate('Y-m-d H:i:s') => 'expired',
            default => null,
        };
    }
}
