<?php

declare(strict_types=1);

namespace Tests\CrisperCode\Database;

use Closure;
use CrisperCode\Database\DatabaseReconnector;
use MeekroDB;
use MeekroDBException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use Tests\CrisperCode\Support\LostConnection;

/**
 * MeekroDB, its hooks and the reconnect are real, on SQLite. Only the lost connection is
 * simulated (LostConnection); nothing here runs against MySQL or MariaDB.
 */
final class DatabaseReconnectorTest extends TestCase
{
    private string $path;

    private MeekroDB $db;

    private DatabaseReconnector $reconnector;

    /** The reconnector's clock, in seconds. */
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
        $this->reconnector = $this->reconnector($this->db);
    }

    protected function tearDown(): void
    {
        if (!isset($this->db)) {
            return;
        }

        $this->db->disconnect();
        @unlink($this->path);
    }

    /**
     * @return array<string, array{int}>
     */
    public static function connectionLostCodes(): array
    {
        return [
            '2006 server has gone away' => [2006],
            '2013 lost connection during query' => [2013],
            '2055 lost connection at a named stage' => [2055],
            '4031 disconnected for inactivity' => [4031],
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

    /**
     * @return array<string, array{string}>
     */
    public static function failingQueries(): array
    {
        return [
            'syntax error' => ['SELEKT 1'],
            'missing table' => ['SELECT 1 FROM no_such_table'],
            'unique constraint' => ["INSERT INTO users (email) VALUES ('twice@example.com')"],
        ];
    }

    #[DataProvider('connectionLostCodes')]
    public function testLostConnectionIsReplacedOnceDropped(int $code): void
    {
        $this->createUser($this->db, 'kept@example.com');
        $lost = LostConnection::replace($this->db, $code);

        $this->assertFails(fn () => $this->userCount(), $code);

        $this->assertSame($lost, $this->db->internal_pdo, 'The connection was replaced within the unit of work.');
        $this->assertTrue($this->reconnector->dropLostConnection());
        $this->assertSame(1, $this->userCount());
        $this->assertNotSame($lost, $this->db->internal_pdo);
        $this->assertFalse($this->reconnector->dropLostConnection());
    }

    #[DataProvider('otherErrorCodes')]
    public function testOtherErrorsLeaveTheConnectionAlone(int $code): void
    {
        $connection = LostConnection::replace($this->db, $code, 'some other error');

        $this->assertFails(fn () => $this->userCount(), $code);

        $this->assertFalse($this->reconnector->dropLostConnection());
        $this->assertSame($connection, $this->db->internal_pdo);
    }

    public function testBeforeRequestDropsALostConnectionWithoutWaitingForItToGoIdle(): void
    {
        LostConnection::replace($this->db);
        $this->assertFails(fn () => $this->userCount());

        $this->reconnector->beforeRequest();

        $this->assertNull($this->db->internal_pdo);
        $this->assertSame(0, $this->userCount());
    }

    #[DataProvider('failingQueries')]
    public function testQueryErrorsOnALiveConnectionLeaveItAlone(string $sql): void
    {
        $connection = $this->db->get();
        $this->createUser($this->db, 'twice@example.com');

        $this->assertFails(fn () => $this->db->query($sql));

        $this->assertFalse($this->reconnector->dropLostConnection());
        $this->assertSame($connection, $this->db->internal_pdo);
    }

    public function testNothingIsDroppedWhileTheConnectionWorks(): void
    {
        $connection = $this->db->get();
        $this->userCount();

        $this->assertFalse($this->reconnector->dropLostConnection());
        $this->assertSame($connection, $this->db->internal_pdo);
    }

    public function testFailedWritesAreNotRetriedAndTheRequestStaysOnTheLostConnection(): void
    {
        $lost = LostConnection::replace($this->db);

        foreach (['first', 'second', 'third'] as $who) {
            $this->assertFails(fn () => $this->createUser($this->db, $who . '@example.com'), 2006);
        }

        $this->assertSame(3, $lost->attempts);
        $this->assertSame($lost, $this->db->internal_pdo);

        $this->reconnector->dropLostConnection();
        $this->assertSame(0, $this->userCount(), 'A failed insert was run on the new connection.');
    }

    public function testTransactionThatLosesItsConnectionWritesNothing(): void
    {
        $this->db->startTransaction();
        $this->createUser($this->db, 'before-loss@example.com');

        // Replacing the PDO closes the real connection, which rolls its transaction back.
        $lost = LostConnection::replace($this->db);

        $this->assertFails(fn () => $this->createUser($this->db, 'after-loss@example.com'), 2006);
        $this->assertFails(fn () => $this->db->rollback(), 2006);
        $this->assertFails(fn () => $this->createUser($this->db, 'carried-on@example.com'), 2006);
        $this->assertSame($lost, $this->db->internal_pdo);

        $this->assertTrue($this->reconnector->dropLostConnection());
        $this->assertSame(0, $this->db->transactionDepth());
        $this->assertSame(0, $this->userCount());

        $this->db->startTransaction();
        $this->createUser($this->db, 'next-request@example.com');
        $this->db->commit();
        $this->assertSame(['next-request@example.com'], $this->db->queryFirstColumn('SELECT email FROM users'));
    }

    public function testDroppingWhileTheDatabaseIsStillDownFailsTheNextQueryAndRecoversAfterwards(): void
    {
        LostConnection::replace($this->db);
        $this->assertFails(fn () => $this->userCount());
        $this->assertTrue($this->reconnector->dropLostConnection());

        // An unopenable DSN stands in for a server that is still down.
        $dsn = $this->db->dsn;
        $this->db->dsn = 'sqlite:' . $this->path . '.missing-directory/db.sqlite';
        $this->assertFails(fn () => $this->userCount());
        $this->assertNull($this->db->internal_pdo);
        $this->assertFalse($this->reconnector->dropLostConnection());

        $this->db->dsn = $dsn;
        $this->assertSame(0, $this->userCount());
    }

    public function testTransactionLeftOpenOnALostConnectionIsNotCountedOnTheNewOne(): void
    {
        $this->db->nested_transactions = true;
        $this->db->startTransaction();
        LostConnection::replace($this->db);
        $this->assertFails(fn () => $this->createUser($this->db, 'lost@example.com'));
        $this->assertSame(1, $this->db->transactionDepth());

        $this->reconnector->beforeRequest();

        $this->assertSame(0, $this->db->transactionDepth());
        $this->assertSame(1, $this->db->startTransaction(), 'The transaction was opened as a savepoint.');
        $this->createUser($this->db, 'rolled-back@example.com');
        $this->db->rollback();
        $this->assertSame(0, $this->userCount());
    }

    /**
     * @param Closure(array<string, Closure>, self): void $loseOrIdle
     */
    #[DataProvider('dropsOnAMockedMeekroDb')]
    public function testTransactionCountIsResetWhateverDisconnectDoes(Closure $loseOrIdle): void
    {
        // A mocked disconnect() leaves the count alone, as MeekroDB before 3.2.1 does.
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
        $db->nested_transactions_count = 2;
        $reconnector = $this->reconnector($db);

        $loseOrIdle($hooks, $this);
        $reconnector->beforeRequest();

        $this->assertSame(0, $db->nested_transactions_count);
    }

    /**
     * @return array<string, array{Closure(array<string, Closure>, self): void}>
     */
    public static function dropsOnAMockedMeekroDb(): array
    {
        return [
            'lost connection' => [static function (array $hooks): void {
                $hooks['run_failed'](['exception' => new MeekroDBException('MySQL server has gone away', 2006)]);
            }],
            'idle connection' => [static function (array $hooks, self $test): void {
                $hooks['run_success']([]);
                $test->now += 5.0;
            }],
        ];
    }

    public function testLostConnectionIsLoggedOnceWithWhatTheDriverSaid(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with(
            $this->anything(),
            $this->callback(static fn (array $context): bool => $context['code'] === 2006
                && str_contains((string) $context['message'], 'MySQL server has gone away'))
        );
        $reconnector = $this->reconnector($this->db, $logger);

        LostConnection::replace($this->db);
        $this->assertFails(fn () => $this->userCount());
        $this->assertFails(fn () => $this->userCount());

        $reconnector->beforeRequest();
    }

    public function testIdleConnectionIsReplacedBeforeTheNextRequest(): void
    {
        $this->createUser($this->db, 'kept@example.com');
        $idle = $this->db->internal_pdo;

        $this->now += 5.0;
        $this->reconnector->beforeRequest();

        $this->assertNull($this->db->internal_pdo);
        $this->assertSame(1, $this->userCount());
        $this->assertNotSame($idle, $this->db->internal_pdo);
    }

    public function testConnectionUsedWithinTheIdleLimitIsKept(): void
    {
        $this->userCount();
        $connection = $this->db->internal_pdo;

        $this->now += 4.999;
        $this->reconnector->beforeRequest();

        $this->assertSame($connection, $this->db->internal_pdo);
    }

    public function testIdleTimeRunsFromTheLastSuccessfulQuery(): void
    {
        $this->userCount();
        $connection = $this->db->internal_pdo;

        $this->now += 4.999;
        $this->userCount();
        $this->now += 4.999;
        $this->reconnector->beforeRequest();

        $this->assertSame($connection, $this->db->internal_pdo);
    }

    public function testConnectionThatOnlyFailsStillGoesIdle(): void
    {
        $this->userCount();
        // Not a code the reconnector knows, as a driver other than MySQL would report a loss.
        LostConnection::replace($this->db, 7, 'server closed the connection unexpectedly');

        $this->now += 3.0;
        $this->assertFails(fn () => $this->userCount(), 7);
        $this->now += 3.0;
        $this->assertFails(fn () => $this->userCount(), 7);
        $this->reconnector->beforeRequest();

        $this->assertNull($this->db->internal_pdo);
        $this->assertSame(0, $this->userCount());
    }

    public function testIdleConnectionIsKeptWithinARequest(): void
    {
        $this->db->startTransaction();
        $this->createUser($this->db, 'slow@example.com');
        $connection = $this->db->internal_pdo;

        $this->now += 3600;
        $this->createUser($this->db, 'slower@example.com');
        $this->db->commit();

        $this->assertSame($connection, $this->db->internal_pdo);
        $this->assertSame(2, $this->userCount());
    }

    public function testNoConnectionIsOpenedToBeDropped(): void
    {
        $db = new MeekroDB('sqlite:' . $this->path, '', '');
        $reconnector = $this->reconnector($db, $this->loggerThatLogsNothing());

        $this->now += 3600;
        $reconnector->beforeRequest();

        $this->assertNull($db->internal_pdo);
    }

    public function testConnectionThatHasRunNoQueryIsKept(): void
    {
        $db = new MeekroDB('sqlite:' . $this->path, '', '');
        $connection = $db->get();
        $reconnector = $this->reconnector($db, $this->loggerThatLogsNothing());

        $this->now += 3600;
        $reconnector->beforeRequest();

        $this->assertSame($connection, $db->internal_pdo);
    }

    public function testConnectionAlreadyGoneIsLeftAlone(): void
    {
        $reconnector = $this->reconnector($this->db, $this->loggerThatLogsNothing());
        $this->userCount();
        $this->db->disconnect();

        $this->now += 3600;
        $reconnector->beforeRequest();

        $this->assertNull($this->db->internal_pdo);
    }

    public function testIdleInMemoryDatabaseIsKept(): void
    {
        $db = new MeekroDB('sqlite::memory:', '', '');
        $this->createUsersTable($db);
        $reconnector = $this->reconnector($db);
        $this->createUser($db, 'in-memory@example.com');

        $this->now += 3600;
        $reconnector->beforeRequest();

        $this->assertSame(1, $this->userCount($db));
    }

    public function testIdleDropIsLoggedBelowWarning(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('warning');
        $logger->expects($this->once())->method('debug')->with($this->anything(), ['idle_seconds' => 7.5]);
        $reconnector = $this->reconnector($this->db, $logger);
        $this->userCount();

        $this->now += 7.5;
        $reconnector->beforeRequest();
    }

    public function testIdleConnectionIsDroppedEvenIfThatCannotBeLogged(): void
    {
        $reconnector = $this->reconnector($this->db, $this->loggerThatThrows());
        $this->userCount();
        $this->now += 5.0;

        $this->assertLogFails(fn () => $reconnector->beforeRequest());

        $this->assertNull($this->db->internal_pdo);
        // The next request gets through.
        $reconnector->beforeRequest();
        $this->assertSame(0, $this->userCount());
    }

    public function testLostConnectionIsDroppedEvenIfItCouldNotBeLogged(): void
    {
        $reconnector = $this->reconnector($this->db, $this->loggerThatThrows());
        LostConnection::replace($this->db);

        $this->assertLogFails(fn () => $this->userCount());

        $reconnector->beforeRequest();
        $this->assertNull($this->db->internal_pdo);
        $this->assertSame(0, $this->userCount());
    }

    private function reconnector(MeekroDB $db, ?LoggerInterface $logger = null): DatabaseReconnector
    {
        return new DatabaseReconnector($db, $logger ?? new NullLogger(), fn (): float => $this->now);
    }

    private function loggerThatLogsNothing(): LoggerInterface&MockObject
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method($this->anything());

        return $logger;
    }

    private function loggerThatThrows(): LoggerInterface
    {
        $logger = $this->createStub(LoggerInterface::class);
        $logger->method('debug')->willThrowException(new RuntimeException('log failed'));
        $logger->method('warning')->willThrowException(new RuntimeException('log failed'));

        return $logger;
    }

    private function assertLogFails(Closure $call): void
    {
        try {
            $call();
        } catch (RuntimeException $e) {
            $this->assertSame('log failed', $e->getMessage());

            return;
        }

        $this->fail('The logger did not throw.');
    }

    private function createUsersTable(MeekroDB $db): void
    {
        $db->query('CREATE TABLE users (email TEXT NOT NULL UNIQUE)');
    }

    private function createUser(MeekroDB $db, string $email): void
    {
        $db->insert('users', ['email' => $email]);
    }

    private function userCount(?MeekroDB $db = null): int
    {
        return (int) ($db ?? $this->db)->queryFirstField('SELECT COUNT(*) FROM users');
    }

    private function assertFails(Closure $query, ?int $code = null): void
    {
        try {
            $query();
        } catch (MeekroDBException $e) {
            $this->assertSame($code ?? $e->getCode(), $e->getCode());

            return;
        }

        $this->fail('The query did not fail.');
    }
}
