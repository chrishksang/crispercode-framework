<?php

declare(strict_types=1);

namespace Tests\CrisperCode\PHPStan\Fixture;

use CrisperCode\Middleware\RequestResetMiddleware;
use Slim\App;
use Slim\Csrf\Guard;

class TraitConsumer
{
    public function plug(Bag $app): void
    {
        $app->add(RequestResetMiddleware::class);
        $app->add(Guard::class);
    }

    // Everything above is, byte for byte, as long as the trait's file down to the same calls.
    use WiresTheStack;
}

final class Bag
{
    public function add(string $item): void
    {
    }
}
