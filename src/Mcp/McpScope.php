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
}
