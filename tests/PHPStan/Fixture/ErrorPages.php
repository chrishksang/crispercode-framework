<?php

declare(strict_types=1);

namespace Tests\CrisperCode\PHPStan\Fixture;

use CrisperCode\Middleware\ErrorMiddleware;

/**
 * An error middleware by what it extends, not by its name.
 */
final class ErrorPages extends ErrorMiddleware
{
}
