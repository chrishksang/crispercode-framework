<?php

declare(strict_types=1);

namespace Tests\CrisperCode\EntityManager;

use CrisperCode\Database\SchemaManager;
use CrisperCode\Entity\McpCall;
use CrisperCode\Entity\McpConnection;
use CrisperCode\EntityFactory;
use CrisperCode\EntityManager\McpCallManager;
use CrisperCode\EntityManager\McpConnectionManager;
use CrisperCode\Mcp\McpScope;
use InvalidArgumentException;
use MeekroDB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class McpConnectionManagerTest extends TestCase
{
    private MeekroDB $db;
    private McpConnectionManager $manager;

    protected function setUp(): void
    {
        $this->db = createTestDatabase();
        $schemaManager = new SchemaManager($this->db);
        $schemaManager->setQuiet(true);
        $schemaManager->syncTable(McpConnection::class);
        $schemaManager->syncTable(McpCall::class);
        $this->manager = new McpConnectionManager($this->db, new EntityFactory($this->db), 'rns');
    }

    public function testAKeyFindsItsConnectionAndIsNotStored(): void
    {
        ['connection' => $created, 'key' => $key] = $this->manager->create(7, ' Claude ', [McpScope::READ], 90);

        $this->assertMatchesRegularExpression('/^rns_[0-9a-f]{64}$/', $key);
        $this->assertStringNotContainsString(substr($key, 4), (string) json_encode($this->row($created->id)));

        $found = $this->manager->authenticate($key);
        $this->assertNotNull($found);
        $this->assertSame($created->id, $found->id);
        $this->assertSame('Claude', $found->name);
        $this->assertSame(substr($key, -4), $found->keyHint);
        $this->assertTrue($found->hasScope(McpScope::READ));
        $this->assertFalse($found->hasScope(McpScope::WRITE));
    }

    public function testAnExpiredKeyIsRefusedButStaysListed(): void
    {
        ['connection' => $connection, 'key' => $key] = $this->manager->create(7, 'Claude', [McpScope::READ], 1);
        $this->assertNotNull($this->manager->authenticate($key));

        $this->db->query('UPDATE mcp_connections SET expires_at = %s', gmdate('Y-m-d H:i:s', time() - 1));

        $this->assertNull($this->manager->authenticate($key));
        $this->assertSame([$connection->id], array_column($this->manager->listForUser(7), 'id'));
    }

    public function testOnlyTheOwnerCanRevoke(): void
    {
        ['connection' => $connection, 'key' => $key] = $this->manager->create(7, 'Claude', [McpScope::READ], null);

        $this->assertFalse($this->manager->revoke(8, $connection->id));
        $this->assertNotNull($this->manager->authenticate($key));

        $this->assertTrue($this->manager->revoke(7, $connection->id));
        $this->assertNull($this->manager->authenticate($key));
        $this->assertFalse($this->manager->revoke(7, $connection->id));
        $this->assertSame([], $this->manager->listForUser(7));
    }

    public function testRevokingAllLeavesOtherUsersAlone(): void
    {
        $this->manager->create(7, 'One', [McpScope::READ], null);
        $this->manager->create(7, 'Two', [McpScope::READ], null);
        $other = $this->manager->create(8, 'Other', [McpScope::READ], null);

        $this->assertSame(2, $this->manager->revokeAllForUser(7));
        $this->assertNotNull($this->manager->authenticate($other['key']));
    }

    public function testLastUseIsWrittenAtMostOnceAMinute(): void
    {
        ['connection' => $connection, 'key' => $key] = $this->manager->create(7, 'Claude', [McpScope::READ], null);
        $this->assertNull($connection->lastUsedAt);

        $recent = gmdate('Y-m-d H:i:s', time() - 30);
        $this->db->query('UPDATE mcp_connections SET last_used_at = %s', $recent);
        $this->manager->authenticate($key);
        $this->assertSame($recent, $this->row($connection->id)['last_used_at']);

        $this->db->query('UPDATE mcp_connections SET last_used_at = %s', gmdate('Y-m-d H:i:s', time() - 90));
        $this->manager->authenticate($key);
        $this->assertGreaterThan($recent, $this->row($connection->id)['last_used_at']);
    }

    /**
     * @return iterable<string, array{string, list<string>, int|null}>
     */
    public static function invalid(): iterable
    {
        yield 'no name' => [' ', [McpScope::READ], null];
        yield 'long name' => [str_repeat('é', 101), [McpScope::READ], null];
        yield 'no scope' => ['Claude', [], null];
        yield 'scope with a space' => ['Claude', ['read write'], null];
        yield 'already expired' => ['Claude', [McpScope::READ], 0];
    }

    /**
     * @param list<string> $scopes
     */
    #[DataProvider('invalid')]
    public function testInvalidConnectionsAreRefused(string $name, array $scopes, ?int $days): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->manager->create(7, $name, $scopes, $days);
    }

    public function testOldCallsAreDeleted(): void
    {
        $calls = new McpCallManager($this->db, new EntityFactory($this->db));
        $connection = $this->manager->create(7, 'Claude', [McpScope::READ], null)['connection'];
        $calls->start($connection, 'old', 10);
        $this->db->query('UPDATE mcp_calls SET created_at = %s', gmdate('Y-m-d H:i:s', time() - 91 * 86400));
        $calls->start($connection, 'new', 10);

        $this->assertSame(1, $calls->cleanupOldCalls());
        $this->assertSame(['new'], array_column($calls->recentForUser(7), 'tool'));
    }

    /**
     * @return array<string, mixed>
     */
    private function row(int $id): array
    {
        return $this->db->queryFirstRow('SELECT * FROM mcp_connections WHERE id = %i', $id) ?? [];
    }
}
