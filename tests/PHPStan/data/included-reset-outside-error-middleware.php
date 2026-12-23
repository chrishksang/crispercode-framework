<?php

declare(strict_types=1);

use CrisperCode\Middleware\ErrorMiddleware;
use CrisperCode\Middleware\RequestResetMiddleware;
use Slim\Csrf\Guard;

/** @var Slim\App<null> $app */

// The file ends with the calls: the one that includes it has the app, and may add to it.
$app->add(ErrorMiddleware::class);
$app->add(Guard::class);
$app->add(RequestResetMiddleware::class);
