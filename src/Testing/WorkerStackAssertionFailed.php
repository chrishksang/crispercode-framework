<?php

declare(strict_types=1);

namespace CrisperCode\Testing;

use RuntimeException;

/**
 * Thrown by WorkerStackAssertions when an app's middleware stack fails a check.
 */
final class WorkerStackAssertionFailed extends RuntimeException
{
}
