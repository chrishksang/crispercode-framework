# CrisperCode Framework

Reusable building blocks for Slim 4 applications: entities, schema sync, auth helpers, middleware, Twig utilities, and envelope encryption.

## Requirements

- PHP 8.4+
- A supported database driver: MySQL/MariaDB, SQLite, or PostgreSQL

## Install

```bash
composer require crispercode/framework
```

## Quick start

### 1) Configure and create a database connection

```php
use CrisperCode\Config\FrameworkConfig;
use CrisperCode\Database\DatabaseFactory;

$config = new FrameworkConfig(
    rootPath: __DIR__,
    environment: 'development',
    appName: 'MyApp',
    dbDriver: 'mysql',
    dbHost: 'localhost',
    dbName: 'myapp',
    dbUser: 'user',
    dbPassword: 'password',
);

$db = DatabaseFactory::create($config);
```

SQLite example:

```php
$config = new FrameworkConfig(
    rootPath: __DIR__,
    environment: 'development',
    appName: 'MyApp',
    dbDriver: 'sqlite',
    dbName: __DIR__ . '/database.sqlite',
);

$db = DatabaseFactory::create($config);
```

### 2) Define an entity

```php
use CrisperCode\Attribute\Column;
use CrisperCode\Entity\EntityBase;

final class Post extends EntityBase
{
    public const TABLE_NAME = 'posts';

    #[Column(type: 'INT', primaryKey: true, autoIncrement: true)]
    public int $id;

    #[Column(type: 'VARCHAR', length: 255)]
    public string $title;

    #[Column(type: 'TEXT')]
    public string $content;
}
```

### 3) Sync schema

This package provides a Symfony Console command for generating/updating tables based on entity attributes:

```bash
php bin/console --help
php bin/console schema:sync
```

### Environment variables (optional)

If you prefer, you can configure database settings via environment variables:

- `DB_DRIVER`, `DB_HOST`, `DB_NAME`, `DB_USER`, `DB_PASSWORD`, `DB_PORT`
- `DB_DSN` (overrides the above)

Legacy `MYSQL_*` variables are also supported.

## Diagnostics

`CrisperCode\Diagnostics` holds the read-only facts behind an admin status page. Controllers, routes and templates stay in the app.

| Class | Reports |
|---|---|
| `BuildInfo` | App version, revision and environment, a validated GitHub release URL, and a `package@version` release name for error trackers |
| `ServerRuntime` | FrankenPHP, Caddy and PHP versions, SAPI, ini limits, extensions, OPcache/JIT, timezone |
| `DatabaseInfoReader` | Driver and server version from the open connection, plus a fixed set of MySQL/MariaDB status values. `DatabaseInfo::$status` holds the raw server values by variable name; `labelledStatus()` returns them labelled and formatted for display |

The framework registers nothing itself. Wire the classes in the app's container (PHP-DI shown):

```php
use CrisperCode\Config\FrameworkConfig;
use CrisperCode\Diagnostics\BuildInfo;
use CrisperCode\Diagnostics\ServerRuntime;

BuildInfo::class => factory(fn (FrameworkConfig $config): BuildInfo => BuildInfo::fromEnvironment(
    $config->getEnvironment(),
    'https://github.com/owner/repo',
)),
ServerRuntime::class => factory(fn (): ServerRuntime => ServerRuntime::fromEnvironment()),
// DatabaseInfoReader autowires from MeekroDB.
```

Unreadable values are null, never a placeholder string, so templates choose their own fallback.

Call `DatabaseInfoReader::read()` on every request rather than caching its result: under FrankenPHP worker mode a container singleton would freeze the values at the worker's first request.

### Image contract

`BuildInfo` reads the `APP_VERSION` and `APP_REVISION` environment variables. Leave both empty for an unreleased build; only an `X.Y.Z` version produces a release link.

Caddy's version is not exposed to PHP, so `ServerRuntime` reads it from a file the image bakes at build time. Add this to the Dockerfile:

```dockerfile
RUN frankenphp version > /etc/frankenphp-version
```

Pass another path to `ServerRuntime::fromEnvironment()` if the file lives elsewhere. A missing or unparseable file leaves `caddyVersion` null (and `frankenphpVersion` too, outside the FrankenPHP SAPI).

## Testing (contributors)

```bash
vendor/bin/phpunit
vendor/bin/phpstan analyse
vendor/bin/phpcs
```

## License

MIT. See [LICENSE](LICENSE).
