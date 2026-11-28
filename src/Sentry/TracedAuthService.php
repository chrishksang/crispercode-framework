<?php

declare(strict_types=1);

namespace CrisperCode\Sentry;

use CrisperCode\EntityManager\RememberTokenManager;
use CrisperCode\Service\AuthService;

/** An AuthService that records remember-me logins as a span. */
final class TracedAuthService extends AuthService
{
    public function attemptRememberMeLogin(?string $userAgent = null, ?string $ipAddress = null): bool
    {
        // No cookie means no work, so no span.
        if (!isset($_COOKIE[RememberTokenManager::COOKIE_NAME])) {
            return parent::attemptRememberMeLogin($userAgent, $ipAddress);
        }

        return Tracing::span(
            'auth.remember_me',
            'validate and rotate remember-me token',
            fn(): bool => parent::attemptRememberMeLogin($userAgent, $ipAddress)
        );
    }
}
