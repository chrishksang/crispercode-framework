<?php

declare(strict_types=1);

namespace CrisperCode\Mcp;

use CrisperCode\Enum\Roles;
use InvalidArgumentException;

/**
 * How a tool is described to assistants, and who may use it.
 */
final readonly class McpToolDefinition
{
    /**
     * @param string $name Lower-case letters, digits and underscores, such as "list_portfolios".
     * @param string $title For people, such as "List portfolios".
     * @param string $description For the assistant: what it returns and when to use it.
     * @param array<string, array<string, mixed>> $properties JSON Schema of each argument by name. Any other
     *                                                        argument is refused.
     * @param list<string> $required The arguments that must be given.
     * @param string $scope What the connection must be allowed to do. Only tools with McpScope::READ are
     *                      announced as read-only.
     * @param list<Roles> $anyRole The user must have one of these; empty for any user.
     * @param bool $destructive Whether it can delete or overwrite. Assistants may then ask the user first.
     *
     * @throws InvalidArgumentException If the name is not valid, or a required argument has no schema.
     */
    public function __construct(
        public string $name,
        public string $title,
        public string $description,
        public array $properties = [],
        public array $required = [],
        public string $scope = McpScope::READ,
        public array $anyRole = [],
        public bool $destructive = false
    ) {
        if (preg_match('/\A[a-z][a-z0-9_]{0,63}\z/', $name) !== 1) {
            throw new InvalidArgumentException("Invalid MCP tool name: {$name}");
        }
        $unknown = array_diff($required, array_keys($properties));
        if ($unknown !== []) {
            throw new InvalidArgumentException("MCP tool {$name} requires undefined: " . implode(', ', $unknown));
        }
    }

    public function isReadOnly(): bool
    {
        return $this->scope === McpScope::READ;
    }
}
