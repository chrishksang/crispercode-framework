<?php

declare(strict_types=1);

namespace CrisperCode\Diagnostics;

final readonly class DatabaseInfo
{
    /** MySQL/MariaDB server variable name => label, in display order. */
    public const array STATUS_LABELS = [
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

    /**
     * @param array<string, string> $status server variable name => raw value; empty unless MySQL/MariaDB
     */
    public function __construct(
        public ?string $driver,
        public ?string $serverVersion,
        public array $status = [],
    ) {
    }

    /**
     * The known status values, labelled and with units applied, for display.
     *
     * @return array<string, string> label => value
     */
    public function labelledStatus(): array
    {
        $labelled = [];
        foreach (self::STATUS_LABELS as $name => $label) {
            if (!isset($this->status[$name])) {
                continue;
            }

            $value = $this->status[$name];
            $labelled[$label] = match ($name) {
                'Uptime' => $this->duration((int) $value),
                'innodb_buffer_pool_size' => $this->megabytes((int) $value),
                default => $value,
            };
        }

        return $labelled;
    }

    private function duration(int $seconds): string
    {
        $days = intdiv($seconds, 86400);
        $hours = intdiv($seconds % 86400, 3600);
        $minutes = intdiv($seconds % 3600, 60);

        return $days > 0 ? "{$days}d {$hours}h {$minutes}m" : "{$hours}h {$minutes}m";
    }

    private function megabytes(int $bytes): string
    {
        return round($bytes / 1048576) . ' MB';
    }
}
