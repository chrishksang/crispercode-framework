<?php

declare(strict_types=1);

namespace CrisperCode\Mcp;

/**
 * Something an AI assistant can do in the app. See docs/mcp.md.
 */
interface McpToolInterface
{
    public function definition(): McpToolDefinition;

    /**
     * Runs only for a caller with the tool's scope and role, with arguments that match its properties. Their
     * defaults are filled in, at the top level only.
     *
     * @param array<string, mixed> $arguments
     * @return array<array-key, mixed> Sent to the assistant as JSON.
     *
     * @throws McpToolError To tell the assistant why it cannot be done. Any other exception is logged, and the
     *                      assistant is told only that the tool failed.
     */
    public function call(array $arguments, McpCaller $caller): array;
}
