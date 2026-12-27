<?php

declare(strict_types=1);

namespace CrisperCode\Entity;

use CrisperCode\Attribute\Column;
use CrisperCode\Attribute\Index;

/** Without its row the user's data cannot be read. */
#[Index(columns: ['user_id'], name: 'idx_user_key_user', unique: true)]
class UserKey extends EntityBase
{
    public const TABLE_NAME = 'user_keys';

    #[Column(type: 'INT')]
    public int $userId;

    #[Column(type: 'INT')]
    public int $schemeVersion;

    #[Column(type: 'VARBINARY', length: 16)]
    public string $kdfSalt;

    #[Column(type: 'INT')]
    public int $kdfOpslimit;

    #[Column(type: 'BIGINT')]
    public int $kdfMemlimit;

    #[Column(type: 'VARBINARY', length: 60)]
    public string $wrappedKey;

    /** Identifies the key without the password. */
    #[Column(type: 'VARBINARY', length: 16)]
    public string $keyCheck;

    #[Column(type: 'DATETIME')]
    public string $createdAt;

    #[Column(type: 'DATETIME')]
    public string $updatedAt;
}
