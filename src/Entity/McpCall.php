<?php

declare(strict_types=1);

namespace CrisperCode\Entity;

use CrisperCode\Attribute\Column;
use CrisperCode\Attribute\Index;

/**
 * One call of an MCP tool. Arguments are not kept: they can hold personal data.
 */
#[Index(columns: ['user_id', 'created_at'], name: 'idx_mcp_call_user_time')]
#[Index(columns: ['created_at'], name: 'idx_mcp_call_time')]
class McpCall extends EntityBase
{
    public const TABLE_NAME = 'mcp_calls';

    /** Running, or the process died before it finished. */
    public const OUTCOME_STARTED = 'started';
    public const OUTCOME_OK = 'ok';

    /** The tool said no with an McpToolError. */
    public const OUTCOME_REFUSED = 'refused';

    /** The tool failed unexpectedly. The exception is in the app's log. */
    public const OUTCOME_FAILED = 'failed';

    #[Column(type: 'INT')]
    public int $userId;

    #[Column(type: 'INT')]
    public int $connectionId;

    #[Column(type: 'VARCHAR', length: 64)]
    public string $tool;

    #[Column(type: 'VARCHAR', length: 16)]
    public string $outcome = self::OUTCOME_STARTED;

    #[Column(type: 'INT', nullable: true)]
    public ?int $durationMs = null;

    /**
     * UTC.
     */
    #[Column(type: 'DATETIME')]
    public string $createdAt;
}
