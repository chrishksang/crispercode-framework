<?php

declare(strict_types=1);

namespace App;

use CrisperCode\Middleware\CsrfMiddleware;
use CrisperCode\Middleware\ErrorMiddleware;
use CrisperCode\Middleware\RequestResetMiddleware;
use DI\Bridge\Slim\Bridge;
use Slim\Csrf\Guard;

$app = Bridge::create(new \DI\Container());

$app->add(RequestResetMiddleware::class);
$app->add(CsrfMiddleware::class);
$app->add(Guard::class);
$app->add(ErrorMiddleware::class);
