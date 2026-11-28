<?php

declare(strict_types=1);

namespace Tests\CrisperCode\Diagnostics;

use CrisperCode\Diagnostics\DatabaseInfo;
use PHPUnit\Framework\TestCase;

class DatabaseInfoTest extends TestCase
{
    /** @param array<string, string> $status */
    private function labelled(array $status): array
    {
        return (new DatabaseInfo(driver: 'mysql', serverVersion: '1.2.3-fixture', status: $status))->labelledStatus();
    }

    public function testStatusKeepsTheRawServerValues(): void
    {
        $info = new DatabaseInfo(driver: 'mysql', serverVersion: '1.2.3-fixture', status: ['Uptime' => '93784']);

        self::assertSame(['Uptime' => '93784'], $info->status);
    }

    public function testLabelledStatusIsOrderedWithUnitsApplied(): void
    {
        self::assertSame([
            'Uptime' => '1d 2h 3m',
            'Connections' => '3',
            'InnoDB buffer pool' => '128 MB',
        ], $this->labelled([
            'innodb_buffer_pool_size' => '134217728',
            'Threads_connected' => '3',
            'Uptime' => '93784',
        ]));
    }

    public function testUptimeUnderADayOmitsDays(): void
    {
        self::assertSame(['Uptime' => '0h 5m'], $this->labelled(['Uptime' => '300']));
    }

    public function testUnknownVariablesAreNotLabelled(): void
    {
        self::assertSame([], $this->labelled(['Bytes_sent' => '1']));
    }

    public function testNoStatusMeansNoLabels(): void
    {
        self::assertSame([], (new DatabaseInfo(driver: 'sqlite', serverVersion: '1.2.3'))->labelledStatus());
    }
}
