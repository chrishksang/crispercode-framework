<?php

declare(strict_types=1);

namespace Tests\CrisperCode\PHPStan\Fixture;

use CrisperCode\Middleware\RequestResetMiddleware;
use Slim\App;

/**
 * Keeps the app it is given, and adds to it later.
 */
final class Kernel
{
    // Without a class using it, PHPStan does not analyse the trait at all.
    use WiresTheStack;

    /**
     * @param App<null> $app
     */
    public function __construct(public readonly App $app)
    {
    }

    public function addWorkerMiddleware(): void
    {
        $this->app->add(RequestResetMiddleware::class);
    }
}
