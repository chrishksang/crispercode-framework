<?php

declare(strict_types=1);

namespace CrisperCode\Mcp;

use CrisperCode\Entity\McpConnection;
use CrisperCode\Entity\User;
use CrisperCode\Enum\Roles;

/**
 * Who a tool runs for. A tool must return only what this user may see.
 */
final readonly class McpCaller
{
    /**
     * @param list<Roles> $roles Read from the database for this request.
     */
    public function __construct(
        public User $user,
        public McpConnection $connection,
        public array $roles
    ) {
    }

    public function mayUse(McpToolDefinition $tool): bool
    {
        if (!$this->connection->hasScope($tool->scope)) {
            return false;
        }

        return $tool->anyRole === []
            || array_any($tool->anyRole, fn (Roles $role): bool => in_array($role, $this->roles, true));
    }
}
