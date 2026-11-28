<?php

declare(strict_types=1);

namespace Tests\CrisperCode\Sentry;

use CrisperCode\Sentry\TracedAuthService;
use CrisperCode\EntityManager\RememberTokenManager;
use CrisperCode\Service\AuthService;
use PHPUnit\Framework\TestCase;
use Tests\CrisperCode\Support\RecordsSpans;

final class TracedAuthServiceTest extends TestCase
{
    use RecordsSpans;

    /** @var array<string, mixed> */
    private array $originalCookies = [];

    protected function setUp(): void
    {
        $this->originalCookies = $_COOKIE;

        $this->captureSpans();
    }

    protected function tearDown(): void
    {
        $this->releaseSpanCapture();

        $_COOKIE = $this->originalCookies;
    }

    private function service(): TracedAuthService
    {
        return (new \ReflectionClass(TracedAuthService::class))->newInstanceWithoutConstructor();
    }

    public function testRecordsASpanWhenARememberMeCookieIsPresent(): void
    {
        // Base64 of a value with no `:` in it: parseCookieValue() rejects it,
        // so the parent returns before it needs a database - the span is what
        // is being asserted, not the authentication.
        $_COOKIE[RememberTokenManager::COOKIE_NAME] = base64_encode('not-a-series-and-token');

        $service = $this->service();

        $spans = $this->spansRecordedBy(
            static fn(): bool => $service->attemptRememberMeLogin('a-user-agent', '127.0.0.1')
        );

        self::assertSame(
            [['op' => 'auth.remember_me', 'description' => 'validate and rotate remember-me token']],
            $spans
        );
    }

    public function testRecordsNoSpanWhenThereIsNoRememberMeCookie(): void
    {
        unset($_COOKIE[RememberTokenManager::COOKIE_NAME]);

        $service = $this->service();

        self::assertSame(
            [],
            $this->spansRecordedBy(
                static fn(): bool => $service->attemptRememberMeLogin('a-user-agent', '127.0.0.1')
            )
        );
    }

    public function testAnUnparseableCookieStillFailsTheLogin(): void
    {
        $_COOKIE[RememberTokenManager::COOKIE_NAME] = base64_encode('not-a-series-and-token');

        self::assertFalse($this->service()->attemptRememberMeLogin('a-user-agent', '127.0.0.1'));
    }
}
