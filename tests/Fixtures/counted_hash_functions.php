<?php

declare(strict_types=1);

namespace CrisperCode\Service;

use Tests\CrisperCode\Fixtures\HashCalls;

// Loaded by the bootstrap, because PHP keeps the function that a call site found the first time.
function password_verify(#[\SensitiveParameter] string $password, string $hash): bool
{
    HashCalls::$verifiedAgainst[] = $hash;

    return \password_verify($password, $hash);
}
