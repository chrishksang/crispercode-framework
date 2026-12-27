<?php

declare(strict_types=1);

namespace Tests\CrisperCode\Fixtures;

final class HashCalls
{
    /** @var list<string> The hashes the services ran bcrypt against. */
    public static array $verifiedAgainst = [];
}
