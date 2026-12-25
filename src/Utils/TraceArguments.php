<?php

declare(strict_types=1);

namespace CrisperCode\Utils;

use CrisperCode\Config\FrameworkConfig;

/**
 * Keeps function arguments, and so passwords and tokens, out of the traces that are logged or sent.
 */
final class TraceArguments
{
    /**
     * Leaves the setting alone in development, where the arguments help, and in tests, which may check
     * that a secret is marked #[\SensitiveParameter].
     */
    public static function hideWhereDeployed(string $environment): void
    {
        if (
            !in_array(
                $environment,
                [FrameworkConfig::ENVIRONMENT_DEVELOPMENT, FrameworkConfig::ENVIRONMENT_TEST],
                true
            )
        ) {
            ini_set('zend.exception_ignore_args', '1');
        }
    }
}
