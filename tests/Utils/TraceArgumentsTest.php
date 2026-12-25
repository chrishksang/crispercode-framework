<?php

declare(strict_types=1);

namespace Tests\CrisperCode\Utils;

use CrisperCode\Config\FrameworkConfig;
use CrisperCode\Middleware\ErrorMiddleware;
use CrisperCode\Sentry\SentryConfig;
use CrisperCode\Sentry\SentrySetup;
use CrisperCode\Utils\TraceArguments;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Views\Twig;

class TraceArgumentsTest extends TestCase
{
    private string $ignoreArgs;
    private string $maxLength;

    protected function setUp(): void
    {
        $this->ignoreArgs = (string) ini_set('zend.exception_ignore_args', '0');
        $this->maxLength = (string) ini_set('zend.exception_string_param_max_len', '15');
    }

    protected function tearDown(): void
    {
        ini_set('zend.exception_ignore_args', $this->ignoreArgs);
        ini_set('zend.exception_string_param_max_len', $this->maxLength);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function environments(): iterable
    {
        yield 'production' => ['production', true];
        yield 'staging' => ['staging', true];
        yield 'test' => ['test', false];
        yield 'development' => ['development', false];
    }

    #[DataProvider('environments')]
    public function testArgumentsAreHiddenWhereTheAppIsDeployed(string $environment, bool $hidden): void
    {
        TraceArguments::hideWhereDeployed($environment);

        $this->assertSame($hidden, !str_contains($this->trace(), 'hunter2'));
    }

    public function testTheErrorMiddlewareHidesThem(): void
    {
        new ErrorMiddleware(
            new ResponseFactory(),
            $this->createStub(Twig::class),
            new NullLogger(),
            new FrameworkConfig(rootPath: '/tmp')
        );

        $this->assertStringNotContainsString('hunter2', $this->trace());
    }

    public function testStartingSentryHidesThem(): void
    {
        $errorLog = (string) ini_set('error_log', '/dev/null');
        try {
            // Malformed, so that no client is left behind for other tests
            $this->assertFalse(SentrySetup::init(new SentryConfig(dsn: 'not a DSN'), 'production', null));
        } finally {
            ini_set('error_log', $errorLog);
        }

        $this->assertStringNotContainsString('hunter2', $this->trace());
    }

    private function trace(): string
    {
        try {
            $this->fails('hunter2');
        } catch (\RuntimeException $e) {
            return $e->getTraceAsString();
        }
    }

    private function fails(string $secret): never
    {
        throw new \RuntimeException('Failed with ' . strlen($secret) . ' characters.');
    }
}
