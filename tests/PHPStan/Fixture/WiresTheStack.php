<?php

declare(strict_types=1);

namespace Tests\CrisperCode\PHPStan\Fixture;

use CrisperCode\Middleware\RequestResetMiddleware;
use Slim\App;
use Slim\Csrf\Guard;

trait WiresTheStack
{
    public function wire(App $app): void
    {
        $app->add(RequestResetMiddleware::class);
        $app->add(Guard::class);
    }
}
