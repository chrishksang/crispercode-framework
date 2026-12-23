<?php

declare(strict_types=1);

namespace Tests\CrisperCode\PHPStan\Fixture;

use Slim\App;
use Slim\Factory\AppFactory;

/**
 * Not an app, with an add() of its own that returns one.
 */
final class AppBuilder
{
    public function add(): App
    {
        return AppFactory::create();
    }
}
