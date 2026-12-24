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
        $cache = false;
        if ($config->isProduction()) {
            $cache = $config->getCachePath();
        }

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

        // Empty outside a request that is inside ContentSecurityPolicyMiddleware, which sets and clears it.
        $twig->getEnvironment()->addGlobal(ContentSecurityPolicyMiddleware::TWIG_GLOBAL, '');

        return $twig;
    }
}
