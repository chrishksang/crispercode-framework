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
use CrisperCode\Service\UserKeyService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionParameter;
use RuntimeException;
use SensitiveParameter;
use SensitiveParameterValue;

class SensitiveParametersTest extends TestCase
{
    /**
     * @return iterable<string, array{class-string, string, string}>
     */
    public static function sensitiveParameters(): iterable
    {
        $parameters = [
            [AuthService::class, 'attemptLogin', 'password'],
            [AuthService::class, 'loginWithPassword', 'password'],
            [AuthService::class, 'startSession', 'encryptionKey'],
            [AuthService::class, 'writeLogin', 'encryptionKey'],
            [AuthService::class, 'replaceRememberCookie', 'tokenData'],
            [AuthService::class, 'hashPassword', 'password'],
            [AuthService::class, 'verifyPassword', 'password'],
            [AuthService::class, 'verifyPassword', 'hash'],
            [AuthService::class, 'deriveEncryptionKey', 'password'],
            [AuthService::class, 'upgradePasswordHash', 'password'],
            [AuthService::class, 'mayUseKey', 'encryptionKey'],
            [AuthService::class, 'bareHash', 'hash'],
            [AuthService::class, 'sendRememberCookie', 'value'],
            [UserKeyService::class, 'create', 'password'],
            [UserKeyService::class, 'unlock', 'password'],
            [UserKeyService::class, 'isCurrent', 'key'],
            [UserKeyService::class, 'normalize', 'password'],
            [UserKeyService::class, 'deriveKek', 'password'],
            [UserKeyService::class, 'wrap', 'key'],
            [UserKeyService::class, 'wrap', 'kek'],
            [UserKeyService::class, 'unwrap', 'kek'],
            [UserKeyService::class, 'keyCheck', 'key'],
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
            [FrameworkConfig::class, '__construct', 'baseUrl'],
            [FrameworkConfig::class, 'normaliseBaseUrl', 'baseUrl'],
            [SesEmailService::class, '__construct', 'secretAccessKey'],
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
        $reflected = new ReflectionParameter([$class, $method], $parameter);

        $this->assertCount(1, $reflected->getAttributes(SensitiveParameter::class));
    }

    public function testATraceThroughAFailingLoginDoesNotHoldThePassword(): void
    {
        $password = 'trace-must-not-hold-this';

        $loginAttempts = $this->createStub(LoginAttemptManager::class);
        $loginAttempts->method('getLockoutSecondsRemaining')
            ->willReturnCallback(static fn () => throw new RuntimeException('database gone'));

        // Otherwise a trace may omit arguments or cut them short, and pass with the parameter unmarked.
        $ignoreArgs = ini_set('zend.exception_ignore_args', '0');
        $maxLength = ini_set('zend.exception_string_param_max_len', '1000000');

        $thrown = null;
        $traceAsString = '';
        try {
            $authService = new AuthService(
                $this->createStub(EntityFactory::class),
                $loginAttempts,
                $this->createStub(RememberTokenManager::class),
                new NullLogger()
            );
            $authService->attemptLogin('someone@example.com', $password, '203.0.113.10');
        } catch (RuntimeException $thrown) {
            // Rendered here because the length limit applies when the string is built.
            $traceAsString = $thrown->getTraceAsString();
        } finally {
            ini_set('zend.exception_ignore_args', $ignoreArgs);
            ini_set('zend.exception_string_param_max_len', $maxLength);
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
        $this->assertStringContainsString('someone@example.com', $traceAsString);
        $this->assertStringNotContainsString($password, $traceAsString);
    }
}
