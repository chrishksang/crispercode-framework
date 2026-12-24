<?php

declare(strict_types=1);

namespace Tests\CrisperCode\Fixtures;

use CrisperCode\Service\AuthService;

/**
 * An AuthService that records the remember-me cookies it would send. The CLI
 * keeps no header list to read them back from.
 */
final class CookieRecordingAuthService extends AuthService
{
    /** @var list<array{value: string, expires: int}> */
    public array $cookies = [];

    protected function sendRememberCookie(string $value, int $expires): void
    {
        $this->cookies[] = ['value' => $value, 'expires' => $expires];
    }
}
