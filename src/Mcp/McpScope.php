<?php

declare(strict_types=1);

namespace CrisperCode\Mcp;

/**
 * The scopes every app has. An app can use others of its own, such as "analyse".
 */
final class McpScope
{
    public const READ = 'read';
    public const WRITE = 'write';

    /**
     * @throws \InvalidArgumentException Unless it is 1 to 32 characters from a-z, 0-9, '_', ':', '.' and '-'.
     */
    public static function assertValid(string $scope): void
    {
        if (preg_match('/\A[a-z0-9_:.-]{1,32}\z/', $scope) !== 1) {
            throw new \InvalidArgumentException("Invalid MCP scope: {$scope}");
        }
    }
}
