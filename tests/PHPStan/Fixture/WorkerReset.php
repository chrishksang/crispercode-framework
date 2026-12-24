<?php

declare(strict_types=1);

namespace Tests\CrisperCode\PHPStan\Fixture;

use CrisperCode\Middleware\RequestResetMiddleware;

/**
 * Autoloadable, unlike a class declared in a file under data/, so the rule can see what it extends.
 */
final class WorkerReset extends RequestResetMiddleware
{
}
