<?php

declare(strict_types=1);

namespace App;

use CrisperCode\Middleware\ErrorMiddleware;
use CrisperCode\Middleware\RequestResetMiddleware;
use Slim\App;
use Slim\Csrf\Guard;
use Slim\Factory\AppFactory;

function buildApp(): App
{
    $app = AppFactory::create();
    $app->add(RequestResetMiddleware::class);
    $app->add(Guard::class);
    $app->add(ErrorMiddleware::class);

    return $app;
}

function buildAppCorrectly(): App
{
    $app = AppFactory::create();
    $app->add(Guard::class);
    $app->add(RequestResetMiddleware::class);
    $app->add(ErrorMiddleware::class);

    return $app;
}

final class Kernel
{
    /** @var App<null> */
    private App $app;

    public function __construct()
    {
        $this->app = AppFactory::create();
    }

    public function viaLocal(): void
    {
        $slim = $this->app;
        $slim->add(RequestResetMiddleware::class);
        $slim->add(Guard::class);
        $slim->add(ErrorMiddleware::class);
    }

    public function viaProperty(): void
    {
        $this->app->add(RequestResetMiddleware::class);
        $this->app->add(Guard::class);
        $this->app->add(ErrorMiddleware::class);
    }

    public static function correct(App $app): void
    {
        $app->add(Guard::class);
        $app->add(RequestResetMiddleware::class);
        $app->add(ErrorMiddleware::class);
    }
}

(static function (App $app): App {
    $app->add(RequestResetMiddleware::class);
    $app->add(Guard::class);

    return $app;
})(AppFactory::create())->add(ErrorMiddleware::class);

return static function (App $app): void {
    $app->add(RequestResetMiddleware::class);
    $app->add(Guard::class);
    $app->add(ErrorMiddleware::class);

    $inner = static function (App $app): void {
        $app->add(Guard::class);
        $app->add(RequestResetMiddleware::class);
        $app->add(ErrorMiddleware::class);
    };
};
