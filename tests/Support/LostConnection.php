<?php

declare(strict_types=1);

namespace Tests\CrisperCode\Support;

use MeekroDB;
use PDO;
use PDOException;
use PDOStatement;

/**
 * A PDO whose every statement fails as pdo_mysql does on a closed connection, with the driver's
 * error number in errorInfo.
 */
final class LostConnection extends PDO
{
    /** Statements sent to the dead connection. */
    public int $attempts = 0;

    private function __construct(private readonly int $driverCode, private readonly string $driverMessage)
    {
        parent::__construct('sqlite::memory:');
    }

    public static function replace(
        MeekroDB $db,
        int $driverCode = 2006,
        string $driverMessage = 'MySQL server has gone away'
    ): self {
        // Connect first, as a worker thread that has already served a request.
        $db->get();
        $lost = new self($driverCode, $driverMessage);
        $db->internal_pdo = $lost;

        return $lost;
    }

    /**
     * @param array<array-key, mixed> $options
     */
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        throw $this->failure();
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        throw $this->failure();
    }

    private function failure(): PDOException
    {
        $this->attempts++;

        // As PDO builds it: the SQLSTATE is the code, the driver's number is in errorInfo.
        return new class ($this->driverCode, $this->driverMessage) extends PDOException {
            public function __construct(int $driverCode, string $driverMessage)
            {
                parent::__construct("SQLSTATE[HY000]: General error: {$driverCode} {$driverMessage}");
                $this->code = 'HY000';
                $this->errorInfo = ['HY000', $driverCode, $driverMessage];
            }
        };
    }
}
