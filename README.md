# CrisperCode Framework

Reusable building blocks for Slim 4 applications: entities, schema sync, authentication, middleware, Twig utilities, and envelope encryption.

Requires PHP 8.4+ and MySQL/MariaDB, SQLite or PostgreSQL.

```bash
composer require crispercode/framework
```

Upgrading from an earlier version? Read [UPGRADING.md](UPGRADING.md) first.

## Quick start

Connect to a database:

```php
use CrisperCode\Config\FrameworkConfig;
use CrisperCode\Database\DatabaseFactory;

$config = new FrameworkConfig(
    rootPath: __DIR__,
    environment: 'development',
    appName: 'MyApp',
    dbDriver: 'mysql',   // or 'sqlite', with the file's path as dbName
    dbHost: 'localhost',
    dbName: 'myapp',
    dbUser: 'user',
    dbPassword: 'password',
);

$db = DatabaseFactory::create($config);
```

Define an entity:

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
}
```

List the app's entities in a provider, and give the app a `bin/console`:

```php
use CrisperCode\Console\Application;
use CrisperCode\Console\EntityProvider\EntityProviderInterface;

final class AppEntities implements EntityProviderInterface
{
    public function getEntities(): array
    {
        return [Post::class];
    }
}

exit(Application::create($db, [new AppEntities()])->run());
```

Then create or update the tables, the framework's own included:

```bash
php bin/console schema:sync
```

Add the middleware in this order. Slim runs the one added last first:

```php
$app->add(CsrfMiddleware::class);
$app->add(Guard::class);
$app->add(RequestResetMiddleware::class);
$app->add(ErrorMiddleware::class);
$app->add(ContentSecurityPolicyMiddleware::class);  // optional
```

## Guides

| Guide | Covers |
|---|---|
| [Configuration](docs/configuration.md) | Environment variables, environments, base URL, **trusted proxies**, email |
| [Authentication and rate limits](docs/authentication.md) | Logins, verified emails, limiting registrations and resends |
| [Long-running workers](docs/workers.md) | FrankenPHP worker mode: what to reset between requests, and how to test it |
| [Content Security Policy](docs/content-security-policy.md) | The policy, its nonce, rolling it out |
| [Errors and Sentry](docs/errors-and-sentry.md) | Error responses, what is logged, what reaches Sentry |
| [Tools for AI assistants](docs/mcp.md) | An MCP endpoint, personal keys, permissions, writing tools |
| [Diagnostics](docs/diagnostics.md) | Build, runtime and database facts for a status page |

An app behind a reverse proxy, load balancer or CDN must [configure it as trusted](docs/configuration.md#trusted-proxies), or all its visitors share one login lockout.

## Contributing

```bash
vendor/bin/phpunit
vendor/bin/phpstan analyse
vendor/bin/phpcs
```

## License

MIT. See [LICENSE](LICENSE).
