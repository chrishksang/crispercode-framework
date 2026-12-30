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
     * @param string $name Lower-case letters, digits and underscores, such as "list_posts".
     * @param string $title For people, such as "List posts".
     * @param string $description For the assistant: what it returns and when to use it.
     * @param array<string, array<string, mixed>> $properties JSON Schema of each argument by name. Any other
     *                                                        argument is refused.
     * @param list<string> $required The arguments that must be given.
     * @param string $scope What the connection must be allowed to do. Only tools with McpScope::READ are
     *                      announced as read-only.
     * @param list<Roles> $anyRole The user must have one of these; empty for any user.
     * @param bool $destructive Whether it can delete or overwrite. Assistants may then ask the user first.
     *
     * @throws InvalidArgumentException If the name or scope is not valid, a required argument has no schema, or
     *                                  the tool is destructive with McpScope::READ.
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
        McpScope::assertValid($scope);
        if ($destructive && $this->isReadOnly()) {
            throw new InvalidArgumentException("MCP tool {$name} is destructive, so its scope cannot be read.");
        }
    }

    public function isReadOnly(): bool
    {
        return $this->scope === McpScope::READ;
    }

    /**
     * What the tool receives: objects as arrays, whole numbers as integers even if sent as 5.0, and the
     * defaults of arguments left out.
     *
     * @param array<string, mixed> $sent
     * @return array<string, mixed>
     */
    public function arguments(array $sent): array
    {
        /** @var array<string, mixed> $arguments */
        $arguments = json_decode(json_encode($sent, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
        foreach ($this->properties as $name => $schema) {
            if (array_key_exists('default', $schema) && !array_key_exists($name, $arguments)) {
                $arguments[$name] = $schema['default'];
            }
        }

        return $arguments;
    }
}
