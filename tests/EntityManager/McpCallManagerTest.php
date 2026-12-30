<?php

declare(strict_types=1);

namespace Tests\CrisperCode\EntityManager;

use CrisperCode\Database\SchemaManager;
use CrisperCode\Entity\McpCall;
use CrisperCode\Entity\McpConnection;
use CrisperCode\EntityFactory;
use CrisperCode\EntityManager\McpCallManager;
use PHPUnit\Framework\TestCase;

class McpCallManagerTest extends TestCase
{
    public function testOldCallsAreDeleted(): void
    {
        $db = createTestDatabase();
        $schemaManager = new SchemaManager($db);
        $schemaManager->setQuiet(true);
        $schemaManager->syncTable(McpCall::class);
        $calls = new McpCallManager($db, new EntityFactory($db));
        $connection = new McpConnection($db);
        $connection->id = 1;
        $connection->userId = 7;

        $calls->start($connection, 'old', 10);
        $db->query('UPDATE mcp_calls SET created_at = %s', gmdate('Y-m-d H:i:s', time() - 91 * 86400));
        $calls->start($connection, 'new', 10);

        $this->assertSame(1, $calls->cleanupOldCalls());
        $this->assertSame(['new'], array_column($calls->recentForUser(7), 'tool'));
    }
}
