<?php

declare(strict_types=1);

namespace Tests\CrisperCode\Cache;

use CrisperCode\Cache\DatabaseCacheBackend;
use CrisperCode\Config\FrameworkConfig;
use CrisperCode\Database\DatabaseFactory;
use MeekroDB;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class DatabaseCacheBackendTest extends TestCase
{
    protected MeekroDB $db;
    protected DatabaseCacheBackend $backend;

    protected function setUp(): void
    {
        $this->db = $this->createMock(MeekroDB::class);
        $this->backend = new DatabaseCacheBackend($this->db);
    }

    public function testGetReturnsValueWhenExists(): void
    {
        $key = 'test_key';
        $value = 'test_value';

        $this->db->expects($this->once())
            ->method('queryFirstField')
            ->with(
                'SELECT value FROM %l WHERE `name` = %s AND expires > %d',
                'cache',
                $key,
                $this->callback(function ($param) {
                    return is_int($param) && abs($param - time()) <= 5;
                })
            )
            ->willReturn($value);

        $result = $this->backend->get($key);
        $this->assertEquals($value, $result);
    }

    public function testGetReturnsNullWhenNotExists(): void
    {
        $key = 'non_existent_key';

        $this->db->expects($this->once())
            ->method('queryFirstField')
            ->willReturn(null);

        $result = $this->backend->get($key);
        $this->assertNull($result);
    }

    public function testGetReturnsNullForEmptyString(): void
    {
        $key = 'empty_key';

        $this->db->expects($this->once())
            ->method('queryFirstField')
            ->willReturn('');

        $result = $this->backend->get($key);
        $this->assertNull($result);
    }

    public function testSet(): void
    {
        $key = 'test_key';
        $value = 'test_value';
        $expiresIn = 3600;

        $this->db->expects($this->once())
            ->method('insertUpdate')
            ->with(
                'cache',
                $this->callback(function ($data) use ($key, $value, $expiresIn) {
                    return $data['name'] === $key
                        && $data['value'] === $value
                        && isset($data['expires'])
                        && abs(($data['expires'] - time()) - $expiresIn) <= 5;
                })
            );

        $this->backend->set($key, $value, $expiresIn);
    }

    public function testInvalidate(): void
    {
        $pattern = 'test_%';

        $this->db->expects($this->once())
            ->method('query')
            ->with(
                'DELETE FROM %l WHERE `name` LIKE %ss',
                'cache',
                $pattern
            );

        $this->backend->invalidate($pattern);
    }

    private const MYSQL_DDL = <<<'SQL'
CREATE TABLE IF NOT EXISTS `cache` (
    `name` VARCHAR(255) NOT NULL,
    `value` LONGTEXT NOT NULL,
    `expires` INT NOT NULL,
    PRIMARY KEY (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
SQL;

    private const SQLITE_DDL = <<<'SQL'
CREATE TABLE IF NOT EXISTS `cache` (
    `name` VARCHAR(255) NOT NULL,
    `value` TEXT NOT NULL,
    `expires` INTEGER NOT NULL,
    PRIMARY KEY (`name`)
)
SQL;

    private const PGSQL_DDL = <<<'SQL'
CREATE TABLE IF NOT EXISTS "cache" (
    "name" VARCHAR(255) NOT NULL,
    "value" TEXT NOT NULL,
    "expires" BIGINT NOT NULL,
    PRIMARY KEY ("name")
)
SQL;

    /**
     * Returns a mocked connection that reports the given PDO driver.
     */
    private function connectionFor(string $driver): MeekroDB&MockObject
    {
        $pdo = $this->createStub(PDO::class);
        $pdo->method('getAttribute')->willReturnMap([[PDO::ATTR_DRIVER_NAME, $driver]]);
        $db = $this->createMock(MeekroDB::class);
        $db->method('get')->willReturn($pdo);

        return $db;
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function createTableStatements(): array
    {
        return [
            'mysql' => ['mysql', self::MYSQL_DDL],
            'sqlite' => ['sqlite', self::SQLITE_DDL],
            'pgsql' => ['pgsql', self::PGSQL_DDL],
        ];
    }

    #[DataProvider('createTableStatements')]
    public function testCreateTableExecutesTheStatementForTheDriver(string $driver, string $expected): void
    {
        $db = $this->connectionFor($driver);
        $db->expects($this->once())
            ->method('query')
            ->with($expected);

        $this->assertSame($expected, (new DatabaseCacheBackend($db))->createTable());
    }

    public function testCreateTableDryRunReturnsSqlWithoutExecuting(): void
    {
        $db = $this->connectionFor('mysql');
        $db->expects($this->never())->method('query');

        $this->assertSame(self::MYSQL_DDL, (new DatabaseCacheBackend($db))->createTable(true));
    }

    public function testCreateTableHonoursCustomTableName(): void
    {
        $db = $this->connectionFor('mysql');
        $backend = new class ($db) extends DatabaseCacheBackend {
            protected string $table = 'app_cache';
        };

        $expected = str_replace('`cache`', '`app_cache`', self::MYSQL_DDL);
        $db->expects($this->once())
            ->method('query')
            ->with($expected);

        $this->assertSame($expected, $backend->createTable());
    }

    public function testCreateTableThrowsWithoutConnection(): void
    {
        $db = $this->createMock(MeekroDB::class);
        $db->method('get')->willReturn(null);
        $db->expects($this->never())->method('query');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Database connection not initialized');

        (new DatabaseCacheBackend($db))->createTable();
    }

    public function testCreateTableOnSQLiteIsIdempotentAndUsable(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('SQLite PDO extension not available');
        }

        $db = DatabaseFactory::create(new FrameworkConfig(
            rootPath: '/tmp',
            dbDriver: 'sqlite',
            dbName: ':memory:',
        ));
        $backend = new DatabaseCacheBackend($db);

        $this->assertSame(self::SQLITE_DDL, $backend->createTable());

        $backend->set('greeting', 'hello', 60);
        // A second call must neither fail nor drop what is already stored.
        $this->assertSame(self::SQLITE_DDL, $backend->createTable());
        $this->assertSame('hello', $backend->get('greeting'));

        $backend->set('greeting', 'updated', 60);
        $this->assertSame('updated', $backend->get('greeting'));

        $backend->set('stale', 'old', -60);
        $this->assertNull($backend->get('stale'));

        // invalidate() matches any name containing the given text.
        $backend->set('other', 'kept', 60);
        $backend->invalidate('greet');
        $this->assertSame('kept', $backend->get('other'));
        $this->assertNull($backend->get('greeting'));
    }
}
