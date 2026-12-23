<?php

declare(strict_types=1);

use CrisperCode\Middleware\ErrorMiddleware;
use CrisperCode\Middleware\RequestResetMiddleware;
use Slim\App;
use Slim\Csrf\Guard;
use Slim\Factory\AppFactory;

// One may be another name for the other, so calls that take turns are not put in an order.
function takingTurns(App $site, App $api): void
{
    $site->add(Guard::class);
    $api->add(RequestResetMiddleware::class);
    $site->add(ErrorMiddleware::class);
    $api->add(Guard::class);
    $api->add(ErrorMiddleware::class);
}

$site = AppFactory::create();
$api = AppFactory::create();

$site->add(Guard::class);
$site->add(RequestResetMiddleware::class);
$site->add(ErrorMiddleware::class);
$api->add(RequestResetMiddleware::class);
$api->add(Guard::class);
$api->add(ErrorMiddleware::class);

// A reset given to one app says nothing about the other.
function oneWithoutAReset(App $site, App $api): void
{
    $api->add(Guard::class);
    $api->add(RequestResetMiddleware::class);
    $api->add(ErrorMiddleware::class);
    $site->add(Guard::class);
    $site->add(ErrorMiddleware::class);
}
