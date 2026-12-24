<?php

declare(strict_types=1);

namespace Tests\CrisperCode\Security;

use CrisperCode\Config\FrameworkConfig;
use CrisperCode\EntityFactory;
use CrisperCode\EntityManager\EmailVerificationTokenManager;
use CrisperCode\EntityManager\LoginAttemptManager;
use CrisperCode\EntityManager\RememberTokenManager;
use CrisperCode\Service\AuthService;
use CrisperCode\Service\BlindIndexService;
use CrisperCode\Service\Email\EmailServiceInterface;
use CrisperCode\Service\Email\LogEmailService;
use CrisperCode\Service\Email\SesEmailService;
use CrisperCode\Service\EmailVerificationService;
use CrisperCode\Service\EncryptionService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionMethod;
use SensitiveParameter;
use SensitiveParameterValue;
use Tests\CrisperCode\Fixtures\CookieRecordingAuthService;

/**
 * Parameters that carry a password, a raw token or a key must not show their value in a stack trace.
 */
class SensitiveParametersTest extends TestCase
{
    /**
     * @return iterable<string, array{class-string, string, string}>
     */
    public static function sensitiveParameters(): iterable
    {
        $parameters = [
            [AuthService::class, 'attemptLogin', 'password'],
            [AuthService::class, 'startSession', 'encryptionKey'],
            [AuthService::class, 'hashPassword', 'password'],
            [AuthService::class, 'verifyPassword', 'password'],
            [AuthService::class, 'verifyPassword', 'hash'],
            [AuthService::class, 'deriveEncryptionKey', 'password'],
            [AuthService::class, 'upgradePasswordHash', 'password'],
            [AuthService::class, 'sendRememberCookie', 'value'],
            [RememberTokenManager::class, 'createToken', 'encryptionKey'],
            [RememberTokenManager::class, 'validateAndRotateToken', 'token'],
            [RememberTokenManager::class, 'hashToken', 'token'],
            [RememberTokenManager::class, 'verifyTokenHash', 'token'],
            [RememberTokenManager::class, 'verifyTokenHash', 'storedHash'],
            [RememberTokenManager::class, 'formatCookieValue', 'token'],
            [RememberTokenManager::class, 'parseCookieValue', 'cookieValue'],
            [RememberTokenManager::class, 'encryptWithToken', 'data'],
            [RememberTokenManager::class, 'encryptWithToken', 'token'],
            [RememberTokenManager::class, 'decryptWithToken', 'token'],
            [EncryptionService::class, 'encrypt', 'data'],
            [EncryptionService::class, 'encrypt', 'key'],
            [EncryptionService::class, 'decrypt', 'key'],
            [EncryptionService::class, 'deriveKey', 'password'],
            [EmailVerificationTokenManager::class, 'validateToken', 'validator'],
            [EmailVerificationTokenManager::class, 'formatVerificationUrl', 'validator'],
            [EmailVerificationService::class, 'verifyEmail', 'validator'],
            [EmailVerificationService::class, 'renderTextEmail', 'verificationUrl'],
            [BlindIndexService::class, 'generateHash', 'word'],
            [BlindIndexService::class, 'normalize', 'word'],
            [BlindIndexService::class, 'tokenize', 'text'],
            [EmailServiceInterface::class, 'send', 'htmlBody'],
            [EmailServiceInterface::class, 'send', 'textBody'],
            [SesEmailService::class, 'send', 'htmlBody'],
            [SesEmailService::class, 'send', 'textBody'],
            [LogEmailService::class, 'send', 'htmlBody'],
            [LogEmailService::class, 'send', 'textBody'],
            [FrameworkConfig::class, '__construct', 'dbPassword'],
            [FrameworkConfig::class, '__construct', 'dbDsn'],
            [FrameworkConfig::class, '__construct', 'systemMasterKey'],
            [SesEmailService::class, '__construct', 'secretAccessKey'],
            [CookieRecordingAuthService::class, 'sendRememberCookie', 'value'],
        ];

        foreach ($parameters as [$class, $method, $parameter]) {
            yield "{$class}::{$method}(\${$parameter})" => [$class, $method, $parameter];
        }
    }

    /**
     * @param class-string $class
     */
    #[DataProvider('sensitiveParameters')]
    public function testParameterIsMarkedSensitive(string $class, string $method, string $parameter): void
    {
        foreach ((new ReflectionMethod($class, $method))->getParameters() as $reflected) {
            if ($reflected->getName() === $parameter) {
                $this->assertCount(1, $reflected->getAttributes(SensitiveParameter::class));

                return;
            }
        }

        $this->fail("{$class}::{$method}() has no parameter \${$parameter}.");
    }

    public function testATraceThroughAFailingLoginDoesNotHoldThePassword(): void
    {
        if (!isSQLiteAvailable()) {
            $this->markTestSkipped('SQLite PDO extension not available');
        }

        $password = 'trace-must-not-hold-this';

        // With arguments left out of traces there would be nothing to inspect, and with string
        // arguments cut short the trace would not hold the password whether or not it is marked.
        $settings = ['zend.exception_ignore_args' => '0', 'zend.exception_string_param_max_len' => '1000000'];
        $previous = [];
        foreach ($settings as $name => $value) {
            $previous[$name] = ini_set($name, $value);
            if ($previous[$name] === false) {
                $this->markTestSkipped("{$name} cannot be changed here");
            }
        }

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }

        $thrown = null;
        $traceAsString = '';
        try {
            $db = createTestDatabase();
            seedTestDatabase($db);
            $entityFactory = new EntityFactory($db);
            $authService = new CookieRecordingAuthService(
                $entityFactory,
                new LoginAttemptManager($db, $entityFactory),
                new RememberTokenManager($db, $entityFactory),
                new NullLogger()
            );
            $db->query('DROP TABLE login_attempts');

            try {
                $authService->attemptLogin('someone@example.com', $password, '203.0.113.10');
            } catch (\Throwable $thrown) {
                // Rendered here because the length limit applies when the string is built.
                $traceAsString = $thrown->getTraceAsString();
            }
        } finally {
            foreach ($previous as $name => $value) {
                ini_set($name, $value);
            }
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_destroy();
            }
        }

        $this->assertNotNull($thrown, 'The login was expected to throw.');
        $frames = array_values(array_filter(
            $thrown->getTrace(),
            static fn (array $frame): bool => $frame['function'] === 'attemptLogin'
                && ($frame['class'] ?? null) === AuthService::class
        ));

        $this->assertCount(1, $frames);
        $this->assertSame('someone@example.com', $frames[0]['args'][0]);
        $this->assertInstanceOf(SensitiveParameterValue::class, $frames[0]['args'][1]);
        $this->assertStringNotContainsString($password, print_r($frames, true));
        $this->assertStringContainsString('someone@example.com', $traceAsString);
        $this->assertStringNotContainsString($password, $traceAsString);
    }
}
