<?php

declare(strict_types=1);

namespace CrisperCode\EntityManager;

use CrisperCode\Attribute\EntityManagerAttribute;
use CrisperCode\Entity\McpConnection;
use CrisperCode\EntityFactory;
use CrisperCode\Mcp\McpScope;
use InvalidArgumentException;
use MeekroDB;
use MeekroDBException;
use Psr\Log\LoggerInterface;

/**
 * Personal keys that let AI assistants and agents use the app's MCP tools as a user.
 *
 * @extends EntityManagerBase<McpConnection>
 */
#[EntityManagerAttribute(entityClass: McpConnection::class)]
class McpConnectionManager extends EntityManagerBase implements EntityManagerInterface
{
    /**
     * Not secret: it keeps these hashes different from any other hash of the same value.
     */
    private const KEY_HASH_KEY = 'crispercode/mcp-key-hash/v1';

    private const LAST_USED_INTERVAL_SECONDS = 60;

    /**
     * @param string $keyPrefix What keys start with, so that people and secret scanners can recognise them.
     *                          Changing it stops every existing key from working.
     *
     * @throws InvalidArgumentException Unless the prefix is 1 to 20 lower-case letters and digits.
     */
    public function __construct(
        MeekroDB $db,
        EntityFactory $entityFactory,
        private readonly LoggerInterface $logger,
        private readonly string $keyPrefix = 'mcp'
    ) {
        parent::__construct($db, $entityFactory);

        if (preg_match('/\A[a-z0-9]{1,20}\z/', $keyPrefix) !== 1) {
            throw new InvalidArgumentException('An MCP key prefix must be 1 to 20 lower-case letters and digits.');
        }
    }

    /**
     * @param list<string> $scopes What it may do, such as McpScope::READ. A scope does not include another.
     * @param int|null $expiresInDays Null for a key that never expires.
     * @return array{connection: McpConnection, key: string} Show the key to the user now: it cannot be read again.
     *
     * @throws InvalidArgumentException If the name, a scope or the number of days is not valid.
     */
    public function create(int $userId, string $name, array $scopes, ?int $expiresInDays): array
    {
        $name = trim(mb_scrub($name, 'UTF-8'));
        if ($name === '' || mb_strlen($name, 'UTF-8') > McpConnection::NAME_MAX_LENGTH) {
            throw new InvalidArgumentException(
                'A connection name must be 1 to ' . McpConnection::NAME_MAX_LENGTH . ' characters.'
            );
        }
        if ($expiresInDays !== null && ($expiresInDays < 1 || $expiresInDays > 3650)) {
            throw new InvalidArgumentException('A key can expire after 1 to 3650 days.');
        }

        $key = $this->keyPrefix . '_' . bin2hex(random_bytes(32));

        /** @var McpConnection $connection */
        $connection = $this->entityFactory->create(McpConnection::class);
        $connection->userId = $userId;
        $connection->name = $name;
        $connection->tokenHash = self::hashKey($key);
        $connection->keyHint = substr($key, -4);
        $connection->scopes = self::storableScopes($scopes);
        $connection->createdAt = gmdate('Y-m-d H:i:s');
        $connection->expiresAt = $expiresInDays === null
            ? null
            : gmdate('Y-m-d H:i:s', time() + $expiresInDays * 86400);
        $connection->save();

        return ['connection' => $connection, 'key' => $key];
    }

    /**
     * Finds the active connection a key belongs to, and notes that it was used. Logs why a key is rejected.
     *
     * Needs no rate limit: a key is 256 random bits, and anything of another form never reaches the database.
     */
    public function authenticate(#[\SensitiveParameter] string $key): ?McpConnection
    {
        if (preg_match('/\A' . $this->keyPrefix . '_[0-9a-f]{64}\z/', $key) !== 1) {
            return $this->reject('malformed');
        }

        $connection = $this->entityFactory->findOneBy(McpConnection::class, ['token_hash' => self::hashKey($key)]);
        if ($connection === null) {
            return $this->reject('unknown');
        }
        if (!$connection->isActive()) {
            return $this->reject($connection->revokedAt !== null ? 'revoked' : 'expired', $connection);
        }

        $this->noteUse($connection);

        return $connection;
    }

    /**
     * @return array<McpConnection> Newest first, expired ones included and revoked ones left out.
     */
    public function listForUser(int $userId): array
    {
        return array_map(
            $this->loadFromValues(...),
            $this->db->query(
                'SELECT * FROM mcp_connections WHERE user_id = %i AND revoked_at IS NULL ORDER BY id DESC',
                $userId
            )
        );
    }

    /**
     * Takes the user's id so that nobody can revoke someone else's connection.
     *
     * @return bool False if the user has no such connection, or it is already revoked.
     */
    public function revoke(int $userId, int $connectionId): bool
    {
        $this->db->query(
            'UPDATE mcp_connections SET revoked_at = %s WHERE id = %i AND user_id = %i AND revoked_at IS NULL',
            gmdate('Y-m-d H:i:s'),
            $connectionId,
            $userId
        );

        return $this->db->affectedRows() > 0;
    }

    /**
     * @return int Number of connections revoked.
     */
    public function revokeAllForUser(int $userId): int
    {
        $this->db->query(
            'UPDATE mcp_connections SET revoked_at = %s WHERE user_id = %i AND revoked_at IS NULL',
            gmdate('Y-m-d H:i:s'),
            $userId
        );

        return (int) $this->db->affectedRows();
    }

    private function reject(string $reason, ?McpConnection $connection = null): null
    {
        $this->logger->warning('MCP key rejected', [
            'reason' => $reason,
            'user_id' => $connection?->userId,
            'connection_id' => $connection?->id,
        ]);

        return null;
    }

    /**
     * Fast on purpose: the key is random, not a guessable password.
     */
    private static function hashKey(#[\SensitiveParameter] string $key): string
    {
        return hash_hmac('sha256', $key, self::KEY_HASH_KEY);
    }

    /**
     * Not save(), which would write every column and could undo a revocation made meanwhile.
     */
    private function noteUse(McpConnection $connection): void
    {
        $cutoff = gmdate('Y-m-d H:i:s', time() - self::LAST_USED_INTERVAL_SECONDS);
        if ($connection->lastUsedAt !== null && $connection->lastUsedAt > $cutoff) {
            return;
        }

        $connection->lastUsedAt = gmdate('Y-m-d H:i:s');
        try {
            $this->db->query(
                'UPDATE mcp_connections SET last_used_at = %s WHERE id = %i',
                $connection->lastUsedAt,
                $connection->id
            );
        } catch (MeekroDBException) {
            // Such as a locked SQLite file. Not worth refusing a valid key for.
        }
    }

    /**
     * @param list<string> $scopes
     */
    private static function storableScopes(array $scopes): string
    {
        array_walk($scopes, McpScope::assertValid(...));

        $stored = implode(' ', array_unique($scopes));
        if ($stored === '' || strlen($stored) > McpConnection::SCOPES_MAX_LENGTH) {
            throw new InvalidArgumentException('A connection needs at least one scope, and not too many to store.');
        }

        return $stored;
    }
}
