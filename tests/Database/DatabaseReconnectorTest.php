<?php

declare(strict_types=1);

namespace Tests\CrisperCode\Database;

use Closure;
use CrisperCode\Database\DatabaseReconnector;
use MeekroDB;
use MeekroDBException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use ReflectionClass;
use Tests\CrisperCode\Support\LostConnection;

/**
 * A lost connection is simulated at the PDO (Tests\CrisperCode\Support\LostConnection); MeekroDB,
 * its hooks and the reconnect are real, on SQLite. Nothing here runs against MySQL or MariaDB.
 */
final class DatabaseReconnectorTest extends TestCase
{
    private string $path;

    private MeekroDB $db;

    private DatabaseReconnector $reconnector;

    /** What the reconnector reads as the time, in seconds. */
    private float $now = 1_000_000.0;

    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('pdo_sqlite extension not available');
        }

        // In a file: in memory, a new connection would be a new, empty database.
        $this->path = sys_get_temp_dir() . '/framework-reconnect-' . bin2hex(random_bytes(8)) . '.sqlite';
        $this->db = new MeekroDB('sqlite:' . $this->path, '', '');
        $this->createUsersTable($this->db);
        $this->reconnector = new DatabaseReconnector($this->db, new NullLogger(), fn (): float => $this->now);
    }

    protected function tearDown(): void
    {
        if (!isset($this->db)) {
            return;
        }

        $this->db->disconnect();
        @unlink($this->path);
    }

    private function createUsersTable(MeekroDB $db): void
    {
        $db->query(
            'CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT NOT NULL UNIQUE, '
            . 'password_hash TEXT NOT NULL)'
        );
    }

    private function createUser(MeekroDB $db, string $email): void
    {
        $db->insert('users', ['email' => $email, 'password_hash' => 'x']);
    }

    /**
     * @return array<string, array{int}>
     */
    public static function connectionLostCodes(): array
    {
        return [
            '2006 server has gone away' => [2006],
            '2013 lost connection during query' => [2013],
            '1053 server shutdown in progress' => [1053],
            '1927 connection was killed' => [1927],
        ];
    }

    /**
     * @return array<string, array{int}>
     */
    public static function otherErrorCodes(): array
    {
        return [
            '1064 syntax error' => [1064],
            '1062 duplicate entry' => [1062],
            '1146 no such table' => [1146],
            '1205 lock wait timeout' => [1205],
            '1213 deadlock' => [1213],
            '1317 query interrupted' => [1317],
            '1040 too many connections' => [1040],
            '2002 cannot connect' => [2002],
        ];
    }

    #[DataProvider('connectionLostCodes')]
    public function testLostConnectionIsReplacedOnceDropped(int $code): void
    {
        $this->createUser($this->db, 'kept@example.com');
        $lost = LostConnection::replace($this->db, $code);

        try {
            $this->db->queryFirstField('SELECT COUNT(*) FROM users');
            $this->fail('The query on the lost connection did not fail.');
        } catch (MeekroDBException $e) {
            // Not swallowed: the request that met the dead connection fails.
            $this->assertSame($code, $e->getCode());
        }

        $this->assertSame($lost, $this->db->internal_pdo, 'The connection was replaced within the unit of work.');
        $this->assertTrue($this->reconnector->dropLostConnection());
        $this->assertSame('1', (string) $this->db->queryFirstField('SELECT COUNT(*) FROM users'));
        $this->assertNotSame($lost, $this->db->internal_pdo);

        // Once per loss.
        $this->assertFalse($this->reconnector->dropLostConnection());
    }

    #[DataProvider('otherErrorCodes')]
    public function testOtherErrorsLeaveTheConnectionAlone(int $code): void
    {
        $connection = LostConnection::replace($this->db, $code, 'some other error');

        try {
            $this->db->queryFirstField('SELECT COUNT(*) FROM users');
            $this->fail('The query did not fail.');
        } catch (MeekroDBException $e) {
            $this->assertSame($code, $e->getCode());
        }

        $this->assertFalse($this->reconnector->dropLostConnection());
        $this->assertSame($connection, $this->db->internal_pdo);
    }

    /**
     * The same, as the worker loop asks it: no idle time has passed, the failed query alone
     * gets the connection dropped.
     */
    #[DataProvider('connectionLostCodes')]
    public function testBeforeRequestDropsALostConnection(int $code): void
    {
        $lost = LostConnection::replace($this->db, $code);

        try {
            $this->db->queryFirstField('SELECT COUNT(*) FROM users');
            $this->fail('The query on the lost connection did not fail.');
        } catch (MeekroDBException) {
            $this->assertSame($lost, $this->db->internal_pdo);
        }

        $this->reconnector->beforeRequest();

        $this->assertNull($this->db->internal_pdo);
        $this->assertSame('0', (string) $this->db->queryFirstField('SELECT COUNT(*) FROM users'));
    }

    #[DataProvider('otherErrorCodes')]
    public function testBeforeRequestKeepsTheConnectionAfterOtherErrors(int $code): void
    {
        $connection = LostConnection::replace($this->db, $code, 'some other error');

        try {
            $this->db->queryFirstField('SELECT COUNT(*) FROM users');
            $this->fail('The query did not fail.');
        } catch (MeekroDBException) {
        }

        $this->reconnector->beforeRequest();

        $this->assertSame($connection, $this->db->internal_pdo);
    }

    public function testQueryErrorsOnALiveConnectionLeaveItAlone(): void
    {
        $connection = $this->db->get();
        $this->createUser($this->db, 'twice@example.com');

        foreach (
            [
                'syntax error' => fn () => $this->db->query('SELEKT 1'),
                'missing table' => fn () => $this->db->query('SELECT 1 FROM no_such_table'),
                'unique constraint' => fn () => $this->createUser($this->db, 'twice@example.com'),
            ] as $what => $query
        ) {
            try {
                $query();
                $this->fail("The query did not fail: {$what}.");
            } catch (MeekroDBException) {
                $this->assertFalse($this->reconnector->dropLostConnection(), $what);
                $this->assertSame($connection, $this->db->internal_pdo, $what);
            }
        }
    }

    public function testNothingIsDroppedWhileTheConnectionWorks(): void
    {
        $connection = $this->db->get();
        $this->db->queryFirstField('SELECT COUNT(*) FROM users');

        $this->assertFalse($this->reconnector->dropLostConnection());
        $this->assertSame($connection, $this->db->internal_pdo);
    }

    public function testFailedWriteIsNotRetried(): void
    {
        $lost = LostConnection::replace($this->db);

        try {
            $this->db->insert('users', ['email' => 'lost@example.com', 'password_hash' => 'x']);
            $this->fail('The insert on the lost connection did not fail.');
        } catch (MeekroDBException $e) {
            $this->assertSame(2006, $e->getCode());
        }

        $this->assertSame(1, $lost->attempts, 'The insert was sent twice.');

        $this->reconnector->dropLostConnection();
        $this->assertSame(
            '0',
            (string) $this->db->queryFirstField('SELECT COUNT(*) FROM users'),
            'The failed insert was run on the new connection.'
        );
    }

    /**
     * Every query after the loss fails too, until the connection is dropped between requests:
     * nothing of a request that lost its connection reaches a new one.
     */
    public function testRestOfTheRequestStaysOnTheLostConnection(): void
    {
        $lost = LostConnection::replace($this->db);

        foreach (['first', 'second', 'third'] as $what) {
            try {
                $this->db->insert('users', ['email' => $what . '@example.com', 'password_hash' => 'x']);
                $this->fail("The {$what} insert did not fail.");
            } catch (MeekroDBException $e) {
                $this->assertSame(2006, $e->getCode());
            }
        }

        $this->assertSame(3, $lost->attempts);
        $this->assertSame($lost, $this->db->internal_pdo);
    }

    /**
     * A transaction that loses its connection: what it wrote is gone with the connection, and
     * neither the statements after the loss nor the rollback are run on a new connection, where
     * each statement would commit by itself.
     */
    public function testTransactionThatLosesItsConnectionWritesNothing(): void
    {
        $this->db->startTransaction();
        $this->createUser($this->db, 'before-loss@example.com');

        // The real connection closes here, as the server's end did: its transaction is rolled back.
        $lost = LostConnection::replace($this->db);

        try {
            $this->createUser($this->db, 'after-loss@example.com');
            $this->fail('The insert on the lost connection did not fail.');
        } catch (MeekroDBException) {
            // What a service does in its catch block. It fails too.
            try {
                $this->db->rollback();
                $this->fail('The rollback on the lost connection did not fail.');
            } catch (MeekroDBException $e) {
                $this->assertSame(2006, $e->getCode());
            }
        }

        // Code that swallowed the failure and carried on gets nowhere either.
        try {
            $this->createUser($this->db, 'carried-on@example.com');
            $this->fail('An insert after the failed transaction did not fail.');
        } catch (MeekroDBException $e) {
            $this->assertSame(2006, $e->getCode());
        }
        $this->assertSame($lost, $this->db->internal_pdo);

        // The next request.
        $this->assertTrue($this->reconnector->dropLostConnection());
        $this->assertSame(0, $this->db->transactionDepth());
        $this->assertSame('0', (string) $this->db->queryFirstField('SELECT COUNT(*) FROM users'));

        // And the new connection commits as usual.
        $this->db->startTransaction();
        $this->createUser($this->db, 'next-request@example.com');
        $this->db->commit();
        $this->assertSame(
            ['next-request@example.com'],
            $this->db->queryFirstColumn('SELECT email FROM users')
        );
    }

    public function testDroppingWhileTheDatabaseIsStillDownFailsTheNextQueryAndRecoversAfterwards(): void
    {
        LostConnection::replace($this->db);
        try {
            $this->db->queryFirstField('SELECT COUNT(*) FROM users');
        } catch (MeekroDBException) {
        }
        $this->assertTrue($this->reconnector->dropLostConnection());

        // Still down: the new connection cannot be opened. MeekroDB keeps none, so there is nothing to drop.
        $dsn = $this->db->dsn;
        $this->db->dsn = 'sqlite:' . $this->path . '.missing-directory/db.sqlite';
        try {
            $this->db->queryFirstField('SELECT COUNT(*) FROM users');
            $this->fail('The query did not fail while the database could not be opened.');
        } catch (MeekroDBException) {
            $this->assertNull($this->db->internal_pdo);
            $this->assertFalse($this->reconnector->dropLostConnection());
        }

        // Back up: the next query connects.
        $this->db->dsn = $dsn;
        $this->assertSame('0', (string) $this->db->queryFirstField('SELECT COUNT(*) FROM users'));
    }

    /**
     * A request that died inside a transaction never rolled it back, so MeekroDB still counts
     * it. With nested transactions on, that count would turn the next request's transaction
     * into a savepoint on a connection that has none open.
     */
    public function testTransactionLeftOpenOnALostConnectionIsNotCountedOnTheNewOne(): void
    {
        $this->db->nested_transactions = true;
        $this->db->startTransaction();
        LostConnection::replace($this->db);
        try {
            $this->createUser($this->db, 'lost@example.com');
            $this->fail('The insert on the lost connection did not fail.');
        } catch (MeekroDBException) {
            $this->assertSame(1, $this->db->transactionDepth());
        }

        $this->reconnector->beforeRequest();

        $this->assertSame(0, $this->db->transactionDepth());
        $this->assertSame(1, $this->db->startTransaction(), 'The transaction was opened as a savepoint.');
        $this->createUser($this->db, 'rolled-back@example.com');
        $this->db->rollback();
        $this->assertSame('0', (string) $this->db->queryFirstField('SELECT COUNT(*) FROM users'));
    }

    /**
     * MeekroDB's disconnect() resets its transaction count in 3.2.1, and not in 3.1.6. With a
     * disconnect() that leaves the count alone, as the older one does, the reconnector resets it.
     */
    public function testTransactionCountIsResetWhateverDisconnectDoes(): void
    {
        /** @var array<string, Closure> $hooks */
        $hooks = [];
        $db = $this->createMock(MeekroDB::class);
        $db->method('addHook')->willReturnCallback(
            static function (string $type, Closure $hook) use (&$hooks): void {
                $hooks[$type] = $hook;
            }
        );
        $db->expects($this->once())->method('disconnect');
        $db->nested_transactions_count = 2;
        $reconnector = new DatabaseReconnector($db, new NullLogger(), fn (): float => $this->now);

        $hooks['run_failed'](['exception' => new MeekroDBException('MySQL server has gone away', 2006)]);
        $this->assertSame(2, $db->nested_transactions_count);
        $reconnector->beforeRequest();

        $this->assertSame(0, $db->nested_transactions_count);
    }

    public function testTransactionCountIsResetOnAnIdleDropWhateverDisconnectDoes(): void
    {
        /** @var array<string, Closure> $hooks */
        $hooks = [];
        $db = $this->createMock(MeekroDB::class);
        $db->method('addHook')->willReturnCallback(
            static function (string $type, Closure $hook) use (&$hooks): void {
                $hooks[$type] = $hook;
            }
        );
        $db->expects($this->once())->method('disconnect');
        $db->internal_pdo = $this->db->get();
        $db->dsn = 'mysql:host=db;dbname=app';
        $db->nested_transactions_count = 1;
        $reconnector = new DatabaseReconnector($db, new NullLogger(), fn (): float => $this->now);

        $hooks['post_run']([]);
        $this->now += 5.0;
        $reconnector->beforeRequest();

        $this->assertSame(0, $db->nested_transactions_count);
    }

    public function testLostConnectionIsLoggedWithWhatTheDriverSaid(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with(
            $this->anything(),
            $this->callback(static fn (array $context): bool => $context['code'] === 2006
                && str_contains((string) $context['message'], 'MySQL server has gone away'))
        );
        $reconnector = new DatabaseReconnector($this->db, $logger);

        LostConnection::replace($this->db);
        try {
            $this->db->queryFirstField('SELECT COUNT(*) FROM users');
        } catch (MeekroDBException) {
        }

        $reconnector->beforeRequest();
    }

    /**
     * The exception carries the failed query's parameters - a password hash, a key - and its
     * trace. Held until the thread's next request, it would keep them in memory for as long.
     */
    public function testNothingOfTheFailedQueryIsKeptButTheDriversCodeAndMessage(): void
    {
        LostConnection::replace($this->db);
        try {
            $this->db->query('UPDATE users SET password_hash = %s', 'not-to-be-kept');
            $this->fail('The update on the lost connection did not fail.');
        } catch (MeekroDBException) {
        }

        $kept = [];
        foreach ((new ReflectionClass($this->reconnector))->getProperties() as $property) {
            $value = $property->getValue($this->reconnector);
            if ($value !== $this->db && !$value instanceof Closure && !$value instanceof LoggerInterface) {
                $kept[$property->getName()] = $value;
            }
        }

        $this->assertNotSame([], $kept);
        foreach ($kept as $name => $value) {
            $this->assertTrue($value === null || is_scalar($value), "\${$name} holds a " . get_debug_type($value));
            $this->assertStringNotContainsString('not-to-be-kept', (string) $value, "\${$name}");
        }
    }

    /**
     * A thread that sat out a database restart holds a dead connection and has no failed query
     * to show for it.
     */
    public function testIdleConnectionIsReplacedBeforeTheNextRequest(): void
    {
        $this->createUser($this->db, 'kept@example.com');
        $idle = $this->db->internal_pdo;

        $this->now += 5.0;
        $this->reconnector->beforeRequest();

        $this->assertNull($this->db->internal_pdo);
        $this->assertSame('1', (string) $this->db->queryFirstField('SELECT COUNT(*) FROM users'));
        $this->assertNotSame($idle, $this->db->internal_pdo);
    }

    public function testConnectionUsedWithinTheIdleLimitIsKept(): void
    {
        $this->db->queryFirstField('SELECT COUNT(*) FROM users');
        $connection = $this->db->internal_pdo;

        $this->now += 4.999;
        $this->reconnector->beforeRequest();
        $this->assertSame($connection, $this->db->internal_pdo);

        // Idle time runs from the last query, not from the connection being opened.
        $this->db->queryFirstField('SELECT COUNT(*) FROM users');
        $this->now += 4.999;
        $this->reconnector->beforeRequest();
        $this->assertSame($connection, $this->db->internal_pdo);
    }

    public function testIdleConnectionIsKeptWithinARequest(): void
    {
        $this->db->startTransaction();
        $this->createUser($this->db, 'slow@example.com');
        $connection = $this->db->internal_pdo;

        // Something slow between two statements of one transaction.
        $this->now += 3600;
        $this->createUser($this->db, 'slower@example.com');
        $this->db->commit();

        $this->assertSame($connection, $this->db->internal_pdo);
        $this->assertSame('2', (string) $this->db->queryFirstField('SELECT COUNT(*) FROM users'));
    }

    public function testTransactionLeftOpenOnAnIdleConnectionIsNotCountedOnTheNewOne(): void
    {
        $this->db->startTransaction();
        $this->createUser($this->db, 'abandoned@example.com');

        $this->now += 5;
        $this->reconnector->beforeRequest();

        $this->assertSame(0, $this->db->transactionDepth());
        $this->assertSame('0', (string) $this->db->queryFirstField('SELECT COUNT(*) FROM users'));
    }

    public function testNoConnectionIsOpenedToBeDropped(): void
    {
        $db = new MeekroDB('sqlite:' . $this->path, '', '');
        $reconnector = new DatabaseReconnector($db, $this->loggerThatDropsNothing(), fn (): float => $this->now);

        $this->now += 3600;
        $reconnector->beforeRequest();

        $this->assertNull($db->internal_pdo);
    }

    /**
     * Idle time is counted from a query the reconnector saw. A connection that has run none
     * since the reconnector was made has no such time, and is kept.
     */
    public function testConnectionThatHasRunNoQueryIsKept(): void
    {
        $db = new MeekroDB('sqlite:' . $this->path, '', '');
        $connection = $db->get();
        $reconnector = new DatabaseReconnector($db, $this->loggerThatDropsNothing(), fn (): float => $this->now);

        $this->now += 3600;
        $reconnector->beforeRequest();

        $this->assertSame($connection, $db->internal_pdo);
    }

    /**
     * The connection MeekroDB failed to open, or dropped by itself, is not there to drop.
     */
    public function testConnectionAlreadyGoneIsLeftAlone(): void
    {
        $reconnector = new DatabaseReconnector($this->db, $this->loggerThatDropsNothing(), fn (): float => $this->now);
        $this->db->queryFirstField('SELECT COUNT(*) FROM users');
        $this->db->disconnect();

        $this->now += 3600;
        $reconnector->beforeRequest();

        $this->assertNull($this->db->internal_pdo);
    }

    private function loggerThatDropsNothing(): LoggerInterface
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method($this->anything());

        return $logger;
    }

    /**
     * An in-memory SQLite database is its connection: dropping one drops the other.
     */
    public function testIdleInMemoryDatabaseIsKept(): void
    {
        $db = new MeekroDB('sqlite::memory:', '', '');
        $this->createUsersTable($db);
        $reconnector = new DatabaseReconnector($db, new NullLogger(), fn (): float => $this->now);
        $this->createUser($db, 'in-memory@example.com');

        $this->now += 3600;
        $reconnector->beforeRequest();

        $this->assertSame('1', (string) $db->queryFirstField('SELECT COUNT(*) FROM users'));
    }

    public function testIdleDropIsLoggedBelowWarning(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('warning');
        $logger->expects($this->once())->method('debug')->with($this->anything(), ['idle_seconds' => 7.5]);
        $reconnector = new DatabaseReconnector($this->db, $logger, fn (): float => $this->now);
        $this->db->queryFirstField('SELECT COUNT(*) FROM users');

        $this->now += 7.5;
        $reconnector->beforeRequest();
    }
}
