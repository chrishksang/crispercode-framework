<?php

declare(strict_types=1);

namespace CrisperCode\Diagnostics;

use MeekroDB;
use PDO;
use Throwable;

class DatabaseInfoReader
{
    /** Server variable name => label, in display order. */
    private const array MYSQL_STATUS = [
        'Uptime' => 'Uptime',
        'Threads_connected' => 'Connections',
        'max_connections' => 'Max connections',
        'Max_used_connections' => 'Peak connections',
        'Threads_running' => 'Threads running',
        'Aborted_connects' => 'Aborted connects',
        'Questions' => 'Client statements',
        'Slow_queries' => 'Slow queries',
        'innodb_buffer_pool_size' => 'InnoDB buffer pool',
    ];

    public function __construct(private readonly MeekroDB $db)
    {
    }

    /** Throwable: get() connects lazily, so a bad DSN can surface as any error. */
    public function read(): DatabaseInfo
    {
        try {
            $pdo = $this->db->get();
        } catch (Throwable) {
            return new DatabaseInfo(null, null);
        }

        $driver = $this->attribute($pdo, PDO::ATTR_DRIVER_NAME);

        return new DatabaseInfo(
            driver: $driver,
            serverVersion: $this->attribute($pdo, PDO::ATTR_SERVER_VERSION),
            status: $driver === 'mysql' ? $this->mysqlStatus($pdo) : [],
        );
    }

    /**
     * @param array<string, scalar> $raw server variable name => value
     * @return array<string, string>
     */
    public static function formatStatus(array $raw): array
    {
        $status = [];
        foreach (self::MYSQL_STATUS as $name => $label) {
            if (!isset($raw[$name])) {
                continue;
            }

            $value = (string) $raw[$name];
            $status[$label] = match ($name) {
                'Uptime' => self::duration((int) $value),
                'innodb_buffer_pool_size' => self::megabytes((int) $value),
                default => $value,
            };
        }

        return $status;
    }

    private function attribute(PDO $pdo, int $attribute): ?string
    {
        try {
            $value = $pdo->getAttribute($attribute);
        } catch (Throwable) {
            return null;
        }

        return is_scalar($value) ? (string) $value : null;
    }

    /** @return array<string, string> */
    private function mysqlStatus(PDO $pdo): array
    {
        $names = "'" . implode("','", array_keys(self::MYSQL_STATUS)) . "'";
        $raw = [];

        try {
            foreach (['STATUS', 'VARIABLES'] as $kind) {
                $statement = $pdo->query("SHOW GLOBAL {$kind} WHERE Variable_name IN ({$names})");
                if ($statement !== false) {
                    $raw += $statement->fetchAll(PDO::FETCH_KEY_PAIR);
                }
            }
        } catch (Throwable) {
            return [];
        }

        return self::formatStatus($raw);
    }

    private static function duration(int $seconds): string
    {
        $days = intdiv($seconds, 86400);
        $hours = intdiv($seconds % 86400, 3600);
        $minutes = intdiv($seconds % 3600, 60);

        return $days > 0 ? "{$days}d {$hours}h {$minutes}m" : "{$hours}h {$minutes}m";
    }

    private static function megabytes(int $bytes): string
    {
        return round($bytes / 1048576) . ' MB';
    }
}
