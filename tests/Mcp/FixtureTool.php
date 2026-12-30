<?php

declare(strict_types=1);

namespace Tests\CrisperCode\Mcp;

use CrisperCode\Mcp\McpCaller;
use CrisperCode\Mcp\McpToolDefinition;
use CrisperCode\Mcp\McpToolInterface;

final readonly class FixtureTool implements McpToolInterface
{
    /**
     * @param \Closure(array<string, mixed>, McpCaller): array<array-key, mixed> $run
     */
    public function __construct(private McpToolDefinition $definition, private \Closure $run)
    {
    }

    public function definition(): McpToolDefinition
    {
        return $this->definition;
    }

    public function call(array $arguments, McpCaller $caller): array
    {
        return ($this->run)($arguments, $caller);
    }
}
