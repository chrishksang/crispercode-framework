<?php

declare(strict_types=1);

namespace CrisperCode\Twig;

use CrisperCode\Config\FrameworkConfig;
use CrisperCode\Middleware\ContentSecurityPolicyMiddleware;
use Slim\Views\Twig;
use Twig\Extra\Intl\IntlExtension;

class TwigFactory
{
    public static function create(FrameworkConfig $config): Twig
    {
        // A compiled copy would hide a template edit in development, and a test run must not need a writable cache
        $uncached = [FrameworkConfig::ENVIRONMENT_DEVELOPMENT, FrameworkConfig::ENVIRONMENT_TEST];
        $cache = in_array($config->getEnvironment(), $uncached, true) ? false : $config->getCachePath();

        $twig = Twig::create($config->getTemplatesPath(), ['cache' => $cache]);
        $twig->addExtension(new IntlExtension());
        $twig->addExtension(new DateExtension());
        $twig->addExtension(new AssetVersionExtension(
            $config->getStaticPath(),
            $config->getVendorPath()
        ));

        $twig->getEnvironment()->addGlobal('app_environment', $config->getEnvironment());

        // Twig refuses a new global once it has rendered, so csrf is registered before anything can.
        // The field names are the default guard's; CsrfMiddleware and RequestResetMiddleware set the guard's own.
        $twig->getEnvironment()->addGlobal('csrf', [
            'keys' => [
                'name' => 'csrf_name',
                'value' => 'csrf_value',
            ],
            'name' => null,
            'value' => null,
        ]);

        // Registered here for the same reason; ContentSecurityPolicyMiddleware sets it for each request.
        $twig->getEnvironment()->addGlobal(ContentSecurityPolicyMiddleware::TWIG_GLOBAL, '');

        return $twig;
    }
}
