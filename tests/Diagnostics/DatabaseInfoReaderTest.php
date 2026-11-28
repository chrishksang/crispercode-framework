<?php

declare(strict_types=1);

namespace Tests\CrisperCode\Diagnostics;

use CrisperCode\Diagnostics\DatabaseInfoReader;
use MeekroDB;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class DatabaseInfoReaderTest extends TestCase
{
    private MeekroDB $db;

    protected function setUp(): void
    {
        $this->db = createTestDatabase();
    }

    public function testTheDriverAndVersionComeFromTheOpenConnection(): void
    {
        $info = (new DatabaseInfoReader($this->db))->read();

        self::assertNotNull($info->driver);
        self::assertNotNull($info->serverVersion);
        self::assertMatchesRegularExpression('/^\d+\./', $info->serverVersion);
    }

    public function testMysqlStatusIsOnlyReadForMysql(): void
    {
        $info = (new DatabaseInfoReader($this->db))->read();

        if ($info->driver === 'mysql') {
            self::assertArrayHasKey('Uptime', $info->status);
        } else {
            self::assertSame([], $info->status);
        }
    }

    public function testAnUnreachableDatabaseReadsAsUnknown(): void
    {
        $db = $this->createStub(MeekroDB::class);
        $db->method('get')->willThrowException(new RuntimeException('connection refused'));

        $info = (new DatabaseInfoReader($db))->read();

        self::assertNull($info->driver);
        self::assertNull($info->serverVersion);
        self::assertSame([], $info->status);
    }

    public function testStatusIsLabelledAndOrderedWithUnitsApplied(): void
    {
        $status = DatabaseInfoReader::formatStatus([
            'innodb_buffer_pool_size' => '134217728',
            'Threads_connected' => '3',
            'Uptime' => '93784',
        ]);

        self::assertSame([
            'Uptime' => '1d 2h 3m',
            'Connections' => '3',
            'InnoDB buffer pool' => '128 MB',
        ], $status);
    }

    public function testUptimeUnderADayOmitsDays(): void
    {
        self::assertSame(['Uptime' => '0h 5m'], DatabaseInfoReader::formatStatus(['Uptime' => 300]));
    }

    public function testUnrequestedVariablesAreIgnored(): void
    {
        self::assertSame([], DatabaseInfoReader::formatStatus(['Bytes_sent' => '1']));
    }
}
