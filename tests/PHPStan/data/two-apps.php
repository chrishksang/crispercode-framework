<?php

declare(strict_types=1);

use CrisperCode\Middleware\ErrorMiddleware;
use CrisperCode\Middleware\RequestResetMiddleware;
use Slim\Csrf\Guard;
use Slim\Factory\AppFactory;

$site = AppFactory::create();
$api = AppFactory::create();

$site->add(Guard::class);
$api->add(RequestResetMiddleware::class);
$site->add(RequestResetMiddleware::class);
$api->add(Guard::class);
$site->add(ErrorMiddleware::class);
$api->add(ErrorMiddleware::class);
