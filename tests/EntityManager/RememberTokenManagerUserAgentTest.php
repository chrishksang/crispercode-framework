<?php

declare(strict_types=1);

namespace Tests\CrisperCode\EntityManager;

use CrisperCode\EntityFactory;
use CrisperCode\EntityManager\RememberTokenManager;
use MeekroDB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TestDataFactory;

/**
 * The User-Agent stored with a remember-me token, read back from SQLite.
 *
 * SQLite stores any bytes, so these assert on the stored value; a utf8mb4
 * VARCHAR(500) in MariaDB refuses the insert instead (error 1366 or 1406).
 */
class RememberTokenManagerUserAgentTest extends TestCase
{
    private MeekroDB $db;
    private RememberTokenManager $manager;
    private int $userId;

    protected function setUp(): void
    {
        if (!isSQLiteAvailable()) {
            $this->markTestSkipped('SQLite PDO extension not available');
        }

        $this->db = createTestDatabase();
        seedTestDatabase($this->db);
        $this->manager = new RememberTokenManager($this->db, new EntityFactory($this->db));
        $this->userId = TestDataFactory::createUser($this->db)->id;
    }

    /**
     * @return array<string, array{string|null, string|null}>
     */
    public static function userAgents(): array
    {
        return [
            'ordinary' => ['Mozilla/5.0 (X11; Linux x86_64)', 'Mozilla/5.0 (X11; Linux x86_64)'],
            'null' => [null, null],
            'multibyte character across byte 500' => [str_repeat('a', 499) . 'é', str_repeat('a', 499) . 'é'],
            'raw invalid byte' => ["Mozilla\xff/5.0", 'Mozilla?/5.0'],
            'truncated multibyte sequence' => ["Mozilla\xe6\x97", 'Mozilla?'],
            '2000 three-byte characters' => [str_repeat('日', 2000), str_repeat('日', 500)],
            '2000 four-byte characters' => [str_repeat('😀', 2000), str_repeat('😀', 500)],
            '600 ASCII characters' => [str_repeat('a', 600), str_repeat('a', 500)],
        ];
    }

    #[DataProvider('userAgents')]
    public function testCreateTokenStoresAUserAgentTheColumnAccepts(?string $userAgent, ?string $expected): void
    {
        $issued = $this->manager->createToken($this->userId, $userAgent, '203.0.113.10');

        $this->assertStorable($expected, $this->storedUserAgent($issued['series']));
    }

    #[DataProvider('userAgents')]
    public function testRotationStoresAUserAgentTheColumnAccepts(?string $userAgent, ?string $expected): void
    {
        $issued = $this->manager->createToken($this->userId, 'original agent', '203.0.113.10');

        $rotated = $this->manager->validateAndRotateToken($issued['series'], $issued['token'], $userAgent);

        $this->assertNotNull($rotated);
        // Rotation without a User-Agent keeps the one already stored.
        $this->assertStorable($expected ?? 'original agent', $this->storedUserAgent($issued['series']));
    }

    private function storedUserAgent(string $series): ?string
    {
        $stored = $this->db->queryFirstField('SELECT user_agent FROM remember_tokens WHERE series = %s', $series);

        return $stored === null ? null : (string) $stored;
    }

    private function assertStorable(?string $expected, ?string $stored): void
    {
        if ($stored !== null) {
            $this->assertTrue(mb_check_encoding($stored, 'UTF-8'), 'The stored User-Agent is not valid UTF-8.');
            $this->assertLessThanOrEqual(500, mb_strlen($stored, 'UTF-8'));
        }

        $this->assertSame($expected, $stored);
    }
}
