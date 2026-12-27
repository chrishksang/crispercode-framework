<?php

declare(strict_types=1);

namespace Tests\CrisperCode\Service;

use Closure;
use CrisperCode\Database\SchemaManager;
use CrisperCode\Entity\UserKey;
use CrisperCode\EntityFactory;
use CrisperCode\Service\UserKeyService;
use CrisperCode\Service\UserKeyUnavailable;
use MeekroDB;
use MeekroDBException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Throwable;

class UserKeyServiceTest extends TestCase
{
    private const USER_ID = 7;
    private const PASSWORD = 'correct-password';
    private const MIB = 1024 * 1024;

    private MeekroDB $db;
    private UserKeyService $userKeys;

    protected function setUp(): void
    {
        if (!isSQLiteAvailable()) {
            $this->markTestSkipped('SQLite PDO extension not available');
        }

        $this->db = createTestDatabase();
        (new SchemaManager($this->db))->setQuiet(true)->syncTable(UserKey::class);
        $this->userKeys = new UserKeyService(new EntityFactory($this->db));
    }

    public function testKeysAndSaltsAreRandom(): void
    {
        $this->assertNotSame(
            $this->userKeys->create(1, self::PASSWORD),
            $this->userKeys->create(2, self::PASSWORD)
        );
        $this->assertCount(2, array_unique($this->db->queryFirstColumn('SELECT kdf_salt FROM user_keys')));
    }

    /** Written out in full because a changed format makes every stored key unreadable. */
    public function testTheStoredFormat(): void
    {
        $key = $this->userKeys->create(self::USER_ID, self::PASSWORD);

        $row = $this->row();
        $this->assertSame(1, (int) $row['scheme_version']);
        $this->assertSame(2, (int) $row['kdf_opslimit']);
        $this->assertSame(19922944, (int) $row['kdf_memlimit']);
        $this->assertSame(16, strlen($row['kdf_salt']));
        $this->assertSame(60, strlen($row['wrapped_key']));
        $this->assertSame(
            substr(hash_hmac('sha256', 'crispercode/user-key-check|v1', $key, true), 0, 16),
            $row['key_check']
        );

        $kek = sodium_crypto_pwhash(
            32,
            self::PASSWORD,
            $row['kdf_salt'],
            2,
            19922944,
            SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13
        );
        $this->assertSame($key, openssl_decrypt(
            substr($row['wrapped_key'], 12, 32),
            'aes-256-gcm',
            $kek,
            OPENSSL_RAW_DATA,
            substr($row['wrapped_key'], 0, 12),
            substr($row['wrapped_key'], 44),
            'crispercode/user-key|v1|7|2|19922944|' . bin2hex($row['kdf_salt'])
        ));
    }

    public function testAStoredRowUnlocksWithItsOwnParameters(): void
    {
        $this->db->insert('user_keys', [
            'user_id' => self::USER_ID,
            'scheme_version' => 1,
            'kdf_salt' => hex2bin('f7e900a1de2e38ac0e1aecb5595d1abe'),
            'kdf_opslimit' => 3,
            'kdf_memlimit' => 8 * self::MIB,
            'wrapped_key' => hex2bin(
                '63e860bcbccc334a1c820d9990837422dc0bca36672a49904c34fd15e9babcb6ef7bac2cf1dbb4338beb1da8'
                . 'bd3bf6a7b299e5c08ecaa1c97247c679'
            ),
            'key_check' => hex2bin('eb0c5d844173256181955f0884cfe1f2'),
            'created_at' => '2026-12-27 12:00:00',
            'updated_at' => '2026-12-27 12:00:00',
        ]);

        $this->assertSame(
            'f2f6ecbdbb00dd49d20e1a5f24f604b223b6b04af13972127fd28b0cbcaa75e4',
            bin2hex($this->userKeys->unlock(self::USER_ID, self::PASSWORD))
        );
    }

    public function testComposedAndDecomposedSpellingsOfAPasswordAreTheSame(): void
    {
        $composed = "caf\u{e9}-password";
        $decomposed = "cafe\u{301}-password";

        $first = $this->userKeys->create(1, $composed);
        $second = $this->userKeys->create(2, $decomposed);

        $this->assertSame($composed, $this->userKeys->normalize($decomposed));
        $this->assertSame($first, $this->userKeys->unlock(1, $decomposed));
        $this->assertSame($second, $this->userKeys->unlock(2, $composed));
    }

    /** Moving the limit would lock out users with longer passwords. */
    public function testOnlyPasswordsUpTo4096BytesAreNormalized(): void
    {
        $filler = str_repeat('a', 4093);

        $this->assertSame("\u{e9}{$filler}", $this->userKeys->normalize("e\u{301}{$filler}"));
        $this->assertSame("e\u{301}{$filler}a", $this->userKeys->normalize("e\u{301}{$filler}a"));
    }

    public function testAPasswordThatIsNotUtf8IsUsedAsGiven(): void
    {
        $password = "caf\xe9-password";
        $key = $this->userKeys->create(self::USER_ID, $password);

        $useExceptions = ini_set('intl.use_exceptions', '1');
        try {
            $this->assertSame($password, $this->userKeys->normalize($password));
        } finally {
            ini_set('intl.use_exceptions', (string) $useExceptions);
        }
        $this->assertSame($key, $this->userKeys->unlock(self::USER_ID, $password));
    }

    /**
     * @return array<string, array{array<string, int|string|Closure(string): string>, string}>
     */
    public static function tamperedRows(): array
    {
        $flipBitAt = static fn (int $offset): Closure => static function (string $value) use ($offset): string {
            $value[$offset] = $value[$offset] ^ "\x01";

            return $value;
        };
        $doesNotOpen = 'The stored key does not open.';
        $aboveMaximum = 'The stored key has Argon2id parameters above the maximum.';

        return [
            'salt of the wrong length' => [['kdf_salt' => 'short'], 'Argon2id failed: '],
            'opslimit above the maximum' => [['kdf_opslimit' => 11], $aboveMaximum],
            'memlimit above the maximum' => [['kdf_memlimit' => 256 * self::MIB + 1], $aboveMaximum],
            'ciphertext' => [['wrapped_key' => $flipBitAt(12)], $doesNotOpen],
            'shortened tag' => [
                ['wrapped_key' => static fn (string $value): string => substr($value, 0, -1)],
                'The stored key has the wrong length.',
            ],
            'version' => [['scheme_version' => 2], 'The stored key has an unknown scheme version.'],
            'key check' => [['key_check' => $flipBitAt(0)], 'The stored key does not match its key check.'],
        ];
    }

    /**
     * @param array<string, int|string|Closure(string): string> $changes
     */
    #[DataProvider('tamperedRows')]
    public function testATamperedRowDoesNotUnlock(array $changes, string $message): void
    {
        $this->userKeys->create(self::USER_ID, self::PASSWORD);
        $row = $this->row();
        foreach ($changes as $column => $change) {
            $changes[$column] = $change instanceof Closure ? $change($row[$column]) : $change;
        }
        $this->db->update('user_keys', $changes, 'user_id=%i', self::USER_ID);

        $this->assertStringStartsWith($message, $this->refusal(self::USER_ID, self::PASSWORD));
    }

    public function testARowMovedToAnotherUserDoesNotUnlock(): void
    {
        $this->userKeys->create(self::USER_ID, self::PASSWORD);
        $this->db->update('user_keys', ['user_id' => 8], 'user_id=%i', self::USER_ID);

        $this->assertSame('The stored key does not open.', $this->refusal(8, self::PASSWORD));
        $this->assertSame('The user has no stored key.', $this->refusal(self::USER_ID, self::PASSWORD));
    }

    public function testCreateRefusesAKeyThatWasNotStoredAsWritten(): void
    {
        $this->db->query(
            "CREATE TRIGGER damage AFTER INSERT ON user_keys "
            . "BEGIN UPDATE user_keys SET wrapped_key = zeroblob(60) WHERE id = NEW.id; END"
        );

        $this->expectException(UserKeyUnavailable::class);

        $this->userKeys->create(self::USER_ID, self::PASSWORD);
    }

    public function testCreateDoesNotReplaceAKey(): void
    {
        $key = $this->userKeys->create(self::USER_ID, self::PASSWORD);

        try {
            $this->userKeys->create(self::USER_ID, 'another-password');
            $this->fail('A second key was created.');
        } catch (Throwable $e) {
            $this->assertInstanceOf(MeekroDBException::class, $e);
        }

        $this->assertSame($key, $this->userKeys->unlock(self::USER_ID, self::PASSWORD));
    }

    public function testOnlyTheStoredKeyIsCurrent(): void
    {
        $key = $this->userKeys->create(self::USER_ID, self::PASSWORD);
        $other = $this->userKeys->create(8, self::PASSWORD);

        $this->assertTrue($this->userKeys->isCurrent(self::USER_ID, $key));
        $this->assertFalse($this->userKeys->isCurrent(self::USER_ID, $other));
        $this->assertFalse($this->userKeys->isCurrent(self::USER_ID, null));

        $this->db->query('DELETE FROM user_keys WHERE user_id = %i', self::USER_ID);
        $this->assertFalse($this->userKeys->isCurrent(self::USER_ID, $key));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function missingExtensions(): array
    {
        return [
            'sodium' => ['-d disable_functions=sodium_crypto_pwhash', 'UserKeyService needs the sodium extension'],
            // PHP warns at startup where sodium is built in
            'intl' => [
                '-n -d display_startup_errors=0 -d extension=sodium',
                'UserKeyService needs the intl extension',
            ],
        ];
    }

    #[DataProvider('missingExtensions')]
    public function testAMissingExtensionIsReportedWhenTheServiceIsBuilt(string $options, string $message): void
    {
        $script = sprintf(
            <<<'PHP'
                require %s;
                $factory = (new ReflectionClass(CrisperCode\EntityFactory::class))->newInstanceWithoutConstructor();
                try {
                    new CrisperCode\Service\UserKeyService($factory);
                    echo 'built';
                } catch (LogicException $e) {
                    echo $e->getMessage();
                }
                PHP,
            var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true)
        );

        exec(escapeshellarg(PHP_BINARY) . " {$options} -r " . escapeshellarg($script) . ' 2>/dev/null', $output);

        $this->assertStringStartsWith($message, implode("\n", $output));
    }

    private function refusal(int $userId, string $password): string
    {
        try {
            $this->userKeys->unlock($userId, $password);
        } catch (UserKeyUnavailable $e) {
            $this->assertStringNotContainsString($password, (string) $e);

            return $e->getMessage();
        }

        $this->fail('The key was unlocked.');
    }

    /**
     * @return array<string, mixed>
     */
    private function row(): array
    {
        $row = $this->db->queryFirstRow('SELECT * FROM user_keys WHERE user_id = %i', self::USER_ID);
        $this->assertNotNull($row);

        return $row;
    }
}
