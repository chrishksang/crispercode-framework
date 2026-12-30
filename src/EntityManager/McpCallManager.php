<?php

declare(strict_types=1);

namespace CrisperCode\EntityManager;

use CrisperCode\Attribute\EntityManagerAttribute;
use CrisperCode\Entity\McpCall;
use CrisperCode\Entity\McpConnection;

/**
 * The log of MCP tool calls, which the rate limit also counts.
 *
 * @extends EntityManagerBase<McpCall>
 */
#[EntityManagerAttribute(entityClass: McpCall::class)]
class McpCallManager extends EntityManagerBase implements EntityManagerInterface
{
    /**
     * Logs a call that is about to run, unless the user has reached the limit over all their connections.
     *
     * Simultaneous calls can overshoot the limit slightly. Calls over it are not logged, so they do not
     * prolong it.
     *
     * @return McpCall|null Null if the limit is reached.
     */
    public function start(McpConnection $connection, string $tool, int $maxPerMinute): ?McpCall
    {
        $recent = (int) $this->db->queryFirstField(
            'SELECT COUNT(*) FROM mcp_calls WHERE user_id = %i AND created_at > %s',
            $connection->userId,
            gmdate('Y-m-d H:i:s', time() - 60)
        );
        if ($recent >= $maxPerMinute) {
            return null;
        }

        /** @var McpCall $call */
        $call = $this->entityFactory->create(McpCall::class);
        $call->userId = $connection->userId;
        $call->connectionId = $connection->id;
        $call->tool = $tool;
        $call->createdAt = gmdate('Y-m-d H:i:s');
        $call->save();

        return $call;
    }

    public function finish(McpCall $call, string $outcome, int $durationMs): void
    {
        $call->outcome = $outcome;
        $call->durationMs = $durationMs;
        $call->save();
    }

    /**
     * @return array<McpCall> Newest first.
     */
    public function recentForUser(int $userId, int $limit = 50): array
    {
        return array_map(
            $this->loadFromValues(...),
            $this->db->query(
                'SELECT * FROM mcp_calls WHERE user_id = %i ORDER BY created_at DESC, id DESC LIMIT %i',
                $userId,
                $limit
            )
        );
    }

    /**
     * The app must schedule this.
     *
     * @return int Number of calls deleted.
     *
     * @throws \InvalidArgumentException If $olderThanDays is less than 1, which would lift the rate limit.
     */
    public function cleanupOldCalls(int $olderThanDays = 90): int
    {
        if ($olderThanDays < 1) {
            throw new \InvalidArgumentException('MCP calls can be cleaned up from 1 day old.');
        }

        $this->db->query(
            'DELETE FROM mcp_calls WHERE created_at < %s',
            gmdate('Y-m-d H:i:s', time() - $olderThanDays * 86400)
        );

        return (int) $this->db->affectedRows();
    }
}
