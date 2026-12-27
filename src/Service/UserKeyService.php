<?php

declare(strict_types=1);

namespace CrisperCode\Service;

use CrisperCode\Entity\UserKey;
use CrisperCode\EntityFactory;

/** Gives each user a random encryption key, stored wrapped under a key derived from their password. */
class UserKeyService
{
    private const SCHEME_VERSION = 1;
    private const KEY_LENGTH = 32;
    private const KEY_CHECK_LENGTH = 16;
    private const KEY_CHECK_LABEL = 'crispercode/user-key-check|v1';

    private const CIPHER = 'aes-256-gcm';
    private const NONCE_LENGTH = 12;
    private const TAG_LENGTH = 16;

    private const NORMALIZE_MAX_BYTES = 4096;

    private const OPSLIMIT = 2;
    private const MEMLIMIT = 19456 * 1024;

    /** So that a changed row cannot exhaust the server. */
    private const MAX_OPSLIMIT = 10;
    private const MAX_MEMLIMIT = 256 * 1024 * 1024;

    public function __construct(private EntityFactory $entityFactory)
    {
        if (!function_exists('sodium_crypto_pwhash')) {
            throw new \LogicException('UserKeyService needs the sodium extension, built with sodium_crypto_pwhash().');
        }
        if (!extension_loaded('intl')) {
            throw new \LogicException('UserKeyService needs the intl extension.');
        }
    }

    /**
     * Creates and stores the user's key. Call it in the transaction that saves the user.
     *
     * @throws UserKeyUnavailable If the stored key cannot be opened again: roll back.
     */
    public function create(int $userId, #[\SensitiveParameter] string $password): string
    {
        $key = random_bytes(self::KEY_LENGTH);

        $row = $this->entityFactory->create(UserKey::class);
        $row->userId = $userId;
        $row->schemeVersion = self::SCHEME_VERSION;
        $row->kdfSalt = random_bytes(SODIUM_CRYPTO_PWHASH_SALTBYTES);
        $row->kdfOpslimit = self::OPSLIMIT;
        $row->kdfMemlimit = self::MEMLIMIT;
        $kek = $this->deriveKek($row, $password);
        $row->wrappedKey = $this->wrap($row, $key, $kek);
        $row->keyCheck = $this->keyCheck($key);
        $row->createdAt = $row->updatedAt = date('Y-m-d H:i:s');
        $row->save();

        return $this->unwrap($this->storedRow($userId), $kek);
    }

    /**
     * @throws UserKeyUnavailable
     */
    public function unlock(int $userId, #[\SensitiveParameter] string $password): string
    {
        $row = $this->storedRow($userId);

        return $this->unwrap($row, $this->deriveKek($row, $password));
    }

    public function isCurrent(int $userId, #[\SensitiveParameter] ?string $key): bool
    {
        if ($key === null) {
            return false;
        }

        $row = $this->findRow($userId);

        return $row instanceof UserKey && hash_equals($row->keyCheck, $this->keyCheck($key));
    }

    /** Keyboards produce different bytes for the same password. Invalid UTF-8 is returned as given. */
    public function normalize(#[\SensitiveParameter] string $password): string
    {
        // Normalizer takes quadratic time on runs of combining marks, and any visitor can send one
        if (strlen($password) > self::NORMALIZE_MAX_BYTES || !mb_check_encoding($password, 'UTF-8')) {
            return $password;
        }

        return \Normalizer::normalize($password, \Normalizer::FORM_C) ?: $password;
    }

    private function findRow(int $userId): ?UserKey
    {
        return $this->entityFactory->findOneBy(UserKey::class, ['user_id' => $userId]);
    }

    private function storedRow(int $userId): UserKey
    {
        $row = $this->findRow($userId) ?? throw new UserKeyUnavailable('The user has no stored key.');

        if ($row->schemeVersion !== self::SCHEME_VERSION) {
            throw new UserKeyUnavailable('The stored key has an unknown scheme version.');
        }
        if ($row->kdfOpslimit > self::MAX_OPSLIMIT || $row->kdfMemlimit > self::MAX_MEMLIMIT) {
            throw new UserKeyUnavailable('The stored key has Argon2id parameters above the maximum.');
        }

        return $row;
    }

    private function deriveKek(UserKey $row, #[\SensitiveParameter] string $password): string
    {
        try {
            return sodium_crypto_pwhash(
                self::KEY_LENGTH,
                $this->normalize($password),
                $row->kdfSalt,
                $row->kdfOpslimit,
                $row->kdfMemlimit,
                SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13
            );
        } catch (\SodiumException $e) {
            throw new UserKeyUnavailable('Argon2id failed: ' . $e->getMessage(), previous: $e);
        }
    }

    private function wrap(UserKey $row, #[\SensitiveParameter] string $key, #[\SensitiveParameter] string $kek): string
    {
        $nonce = random_bytes(self::NONCE_LENGTH);
        $tag = '';
        $ciphertext = openssl_encrypt(
            $key,
            self::CIPHER,
            $kek,
            OPENSSL_RAW_DATA,
            $nonce,
            $tag,
            $this->additionalData($row),
            self::TAG_LENGTH
        );
        if ($ciphertext === false) {
            throw new UserKeyUnavailable('The key could not be wrapped.');
        }

        return $nonce . $ciphertext . $tag;
    }

    private function unwrap(UserKey $row, #[\SensitiveParameter] string $kek): string
    {
        // OpenSSL would accept a shortened tag
        if (strlen($row->wrappedKey) !== self::NONCE_LENGTH + self::KEY_LENGTH + self::TAG_LENGTH) {
            throw new UserKeyUnavailable('The stored key has the wrong length.');
        }

        $key = openssl_decrypt(
            substr($row->wrappedKey, self::NONCE_LENGTH, self::KEY_LENGTH),
            self::CIPHER,
            $kek,
            OPENSSL_RAW_DATA,
            substr($row->wrappedKey, 0, self::NONCE_LENGTH),
            substr($row->wrappedKey, -self::TAG_LENGTH),
            $this->additionalData($row)
        );
        if ($key === false) {
            throw new UserKeyUnavailable('The stored key does not open.');
        }
        if (!hash_equals($row->keyCheck, $this->keyCheck($key))) {
            throw new UserKeyUnavailable('The stored key does not match its key check.');
        }

        return $key;
    }

    private function additionalData(UserKey $row): string
    {
        return implode('|', [
            'crispercode/user-key',
            'v' . $row->schemeVersion,
            $row->userId,
            $row->kdfOpslimit,
            $row->kdfMemlimit,
            bin2hex($row->kdfSalt),
        ]);
    }

    private function keyCheck(#[\SensitiveParameter] string $key): string
    {
        return substr(hash_hmac('sha256', self::KEY_CHECK_LABEL, $key, true), 0, self::KEY_CHECK_LENGTH);
    }
}
