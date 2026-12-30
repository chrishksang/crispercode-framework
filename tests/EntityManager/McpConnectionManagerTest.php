<?php

declare(strict_types=1);

namespace Tests\CrisperCode\EntityManager;

use CrisperCode\Database\SchemaManager;
use CrisperCode\Entity\McpConnection;
use CrisperCode\EntityFactory;
use CrisperCode\EntityManager\McpConnectionManager;
use CrisperCode\Mcp\McpScope;
use InvalidArgumentException;
use MeekroDB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\CrisperCode\Fixtures\RecordingLogger;

class McpConnectionManagerTest extends TestCase
{
    private MeekroDB $db;
    private McpConnectionManager $manager;
    private RecordingLogger $logger;

    protected function setUp(): void
    {
        $this->db = createTestDatabase();
        $schemaManager = new SchemaManager($this->db);
        $schemaManager->setQuiet(true);
        $schemaManager->syncTable(McpConnection::class);
        $this->logger = new RecordingLogger();
        $this->manager = new McpConnectionManager($this->db, new EntityFactory($this->db), $this->logger, 'myapp');
    }

    public function testAKeyFindsItsConnectionAndIsNotStored(): void
    {
        ['connection' => $created, 'key' => $key] = $this->manager->create(7, ' Claude ', [McpScope::READ], 90);

        $this->assertMatchesRegularExpression('/^myapp_[0-9a-f]{64}$/', $key);
        $this->assertStringNotContainsString(substr($key, 6), (string) json_encode($this->row($created->id)));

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

    public function testWhyAKeyIsRejectedIsLoggedWithoutTheKey(): void
    {
        ['connection' => $revoked, 'key' => $revokedKey] = $this->manager->create(7, 'Old', [McpScope::READ], null);
        $this->manager->revoke(7, $revoked->id);
        ['connection' => $expired, 'key' => $expiredKey] = $this->manager->create(8, 'Older', [McpScope::READ], 1);
        $this->db->query(
            'UPDATE mcp_connections SET expires_at = %s WHERE id = %i',
            gmdate('Y-m-d H:i:s', time() - 1),
            $expired->id
        );

        foreach (['nonsense', 'myapp_' . str_repeat('0', 64), $revokedKey, $expiredKey] as $key) {
            $this->assertNull($this->manager->authenticate($key));
        }

        $this->assertSame(array_fill(0, 4, 'MCP key rejected'), $this->logger->messages('warning'));
        $this->assertSame(
            [
                ['reason' => 'malformed', 'user_id' => null, 'connection_id' => null],
                ['reason' => 'unknown', 'user_id' => null, 'connection_id' => null],
                ['reason' => 'revoked', 'user_id' => 7, 'connection_id' => $revoked->id],
                ['reason' => 'expired', 'user_id' => 8, 'connection_id' => $expired->id],
            ],
            array_column($this->logger->records, 'context')
        );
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

    public function testAKeyWorksWhenItsUseCannotBeRecorded(): void
    {
        $key = $this->manager->create(7, 'Claude', [McpScope::READ], null)['key'];
        $this->db->query(
            "CREATE TRIGGER locked BEFORE UPDATE ON mcp_connections BEGIN SELECT RAISE(ABORT, 'locked'); END"
        );

        $this->assertNotNull($this->manager->authenticate($key));
    }

    /**
     * @return array<string, mixed>
     */
    private function row(int $id): array
    {
        return $this->db->queryFirstRow('SELECT * FROM mcp_connections WHERE id = %i', $id) ?? [];
    }
}
