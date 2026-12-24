<?php

declare(strict_types=1);

namespace PolicyOutsideErrorMiddleware;

use CrisperCode\Middleware\ContentSecurityPolicyMiddleware;
use CrisperCode\Middleware\CsrfMiddleware;
use CrisperCode\Middleware\ErrorMiddleware;
use CrisperCode\Middleware\RequestResetMiddleware;
use Slim\App;
use Slim\Csrf\Guard;

function correct(App $app): void
{
    $app->add(CsrfMiddleware::class);
    $app->add(Guard::class);
    $app->add(RequestResetMiddleware::class);
    $app->add(ErrorMiddleware::class);
    $app->add(ContentSecurityPolicyMiddleware::class);
}

function withoutReset(App $app): void
{
    $app->add(CsrfMiddleware::class);
    $app->add(Guard::class);
    $app->add(ErrorMiddleware::class);
    $app->add(ContentSecurityPolicyMiddleware::class);
}

function policyAsAnInstance(App $app, \Slim\Views\Twig $twig): void
{
    $app->add(CsrfMiddleware::class);
    $app->add(Guard::class);
    $app->add(ErrorMiddleware::class);
    $app->add(new ContentSecurityPolicyMiddleware($twig));
}

function policyAsAVariable(App $app, ContentSecurityPolicyMiddleware $policy): void
{
    $app->add(CsrfMiddleware::class);
    $app->add(Guard::class);
    $app->add(ErrorMiddleware::class);
    $app->add($policy);
}
