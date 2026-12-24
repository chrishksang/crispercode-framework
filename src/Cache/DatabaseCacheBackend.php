<?php

declare(strict_types=1);

namespace CrisperCode\Cache;

/**
 * Database-backed cache storage implementation.
 *
 * Stores cache entries in a database table using MeekroDB.
 *
 * @package CrisperCode\Cache
 */
class DatabaseCacheBackend implements CacheBackendInterface
{
    /**
     * Database connection instance.
     */
    protected \MeekroDB $db;

    /**
     * Name of the cache table.
     */
    protected string $table = 'cache';

    /**
     * DatabaseCacheBackend constructor.
     *
     * @param \MeekroDB $db Database connection.
     */
    public function __construct(\MeekroDB $db)
    {
        $this->db = $db;
    }

    /**
     * {@inheritdoc}
     *
     * Note: Returns null for empty strings to match the original implementation.
     * MeekroDB's queryFirstField returns the value, null if not found, or false on error.
     */
    public function get(string $name): ?string
    {
        $value = $this->db->queryFirstField(
            'SELECT value FROM %l WHERE `name` = %s AND expires > %d',
            $this->table,
            $name,
            time()
        );
        // Return null for empty strings, null results, and false errors
        // This maintains backwards compatibility with the original implementation
        return (in_array($value, [false, '', null], true)) ? null : $value;
    }

    /**
     * {@inheritdoc}
     */
    public function set(string $name, string $value, int $expires_in): void
    {
        $this->db->insertUpdate($this->table, [
            'name' => $name,
            'value' => $value,
            'expires' => time() + $expires_in,
        ]);
    }

    /**
     * {@inheritdoc}
     */
    public function invalidate(string $name): void
    {
        $this->db->query('DELETE FROM %l WHERE `name` LIKE %ss', $this->table, $name);
    }

    /**
     * Creates the cache table if it does not exist yet.
     *
     * The table is keyed on `name`, so it cannot be described as an entity
     * (entities always get an auto-increment `id`) and SchemaManager cannot
     * create it. The statement is idempotent and never alters an existing
     * table.
     *
     * @param bool $dryRun When true, the statement is built but not executed.
     * @return string The CREATE TABLE statement.
     *
     * @throws \RuntimeException If the database connection is not initialized.
     */
    public function createTable(bool $dryRun = false): string
    {
        $pdo = $this->db->get();
        if ($pdo === null) {
            throw new \RuntimeException('Database connection not initialized');
        }
        $driver = $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME);

        // PostgreSQL quotes identifiers with double quotes; MySQL and SQLite accept backticks.
        $q = $driver === 'pgsql' ? '"' : '`';
        $table = $q . str_replace($q, $q . $q, $this->table) . $q;

        [$valueType, $expiresType, $tableOptions] = match ($driver) {
            'sqlite' => ['TEXT', 'INTEGER', ''],
            // BIGINT, as a 32-bit INTEGER cannot hold expiry timestamps past 2038.
            'pgsql' => ['TEXT', 'BIGINT', ''],
            default => ['LONGTEXT', 'INT', ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'],
        };

        $sql = <<<SQL
CREATE TABLE IF NOT EXISTS $table (
    {$q}name{$q} VARCHAR(255) NOT NULL,
    {$q}value{$q} $valueType NOT NULL,
    {$q}expires{$q} $expiresType NOT NULL,
    PRIMARY KEY ({$q}name{$q})
)$tableOptions
SQL;

        if (!$dryRun) {
            $this->db->query($sql);
        }

        return $sql;
    }
}
