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

    /** Thrown in place of sending, as a warnings-to-exceptions handler would once headers are sent. */
    public ?\Throwable $cookieFailure = null;

    /** @var list<string> Hashes passwords were verified against. */
    public array $verifiedAgainst = [];

    public function verifyPassword(#[\SensitiveParameter] string $password, #[\SensitiveParameter] string $hash): bool
    {
        $this->verifiedAgainst[] = $hash;

        return parent::verifyPassword($password, $hash);
    }

    protected function sendRememberCookie(#[\SensitiveParameter] string $value, int $expires): void
    {
        if ($this->cookieFailure instanceof \Throwable) {
            throw $this->cookieFailure;
        }

        $this->cookies[] = ['value' => $value, 'expires' => $expires];
    }
}
