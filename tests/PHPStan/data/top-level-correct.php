<?php

declare(strict_types=1);

use CrisperCode\Middleware\CsrfMiddleware;
use CrisperCode\Middleware\ErrorMiddleware;
use CrisperCode\Middleware\RequestLoggingMiddleware;
use CrisperCode\Middleware\RequestResetMiddleware;
use DI\Bridge\Slim\Bridge;
use Slim\Csrf\Guard;
use Slim\Views\Twig;
use Slim\Views\TwigMiddleware;

$container = new DI\Container();

$app = Bridge::create($container);

$app->add(TwigMiddleware::create($app, $container->get(Twig::class)));
$app->add(CsrfMiddleware::class);
$app->add(Guard::class);
$app->add(RequestResetMiddleware::class);
$app->add(RequestLoggingMiddleware::class);
$app->add(ErrorMiddleware::class);

$app->get('/', static fn (): never => exit());

(require __DIR__ . '/routes.php')($app);
