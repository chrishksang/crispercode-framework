<?php

declare(strict_types=1);

namespace CrisperCode\Twig;

use CrisperCode\Config\FrameworkConfig;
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

        // Once Twig has rendered anything it only lets an existing global be
        // updated; adding one throws. Registering csrf here means the first
        // render, whatever it is, cannot leave the view without it. The field
        // names are those of a guard with the default prefix; CsrfMiddleware
        // and RequestResetMiddleware replace them with the guard's own.
        $twig->getEnvironment()->addGlobal('csrf', [
            'keys' => [
                'name' => 'csrf_name',
                'value' => 'csrf_value',
            ],
            'name' => null,
            'value' => null,
        ]);

        return $twig;
    }
}
