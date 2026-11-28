<?php

declare(strict_types=1);

namespace CrisperCode\Diagnostics;

final readonly class DatabaseInfo
{
    /**
     * @param array<string, string> $status label => value; empty unless MySQL/MariaDB
     */
    public function __construct(
        public ?string $driver,
        public ?string $serverVersion,
        public array $status = [],
    ) {
    }
}
