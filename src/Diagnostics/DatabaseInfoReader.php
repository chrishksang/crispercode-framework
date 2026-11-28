<?php

declare(strict_types=1);

namespace CrisperCode\Diagnostics;

use MeekroDB;
use PDO;
use Throwable;

class DatabaseInfoReader
{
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
            status: $driver === 'mysql' ? $this->mysqlStatus() : [],
        );
    }

    private function attribute(PDO $pdo, int $attribute): ?string
    {
        try {
            $value = $pdo->getAttribute($attribute);
        } catch (Throwable) {
            return null;
        }

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * Through MeekroDB rather than the PDO handle, so a connection that went
     * stale while the worker idled is reopened first.
     *
     * @return array<string, string> server variable name => raw value
     */
    private function mysqlStatus(): array
    {
        $status = [];

        foreach (['STATUS', 'VARIABLES'] as $kind) {
            try {
                $rows = $this->db->query(
                    "SHOW GLOBAL {$kind} WHERE Variable_name IN %ls",
                    array_keys(DatabaseInfo::STATUS_LABELS)
                );
            } catch (Throwable) {
                continue;
            }

            foreach ($rows as $row) {
                $status[(string) $row['Variable_name']] = (string) $row['Value'];
            }
        }

        return $status;
    }
}
