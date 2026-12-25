# Diagnostics

Read-only facts for an admin status page. The page itself is the app's. A value that cannot be read is `null`, but an unset version or revision is `''`.

| Class | Reports |
|---|---|
| `BuildInfo` | App version, revision and environment, a GitHub release URL, a release name for error trackers |
| `ServerRuntime` | FrankenPHP, Caddy and PHP versions, ini limits, extensions, OPcache |
| `DatabaseInfoReader` | Driver, server version and MySQL/MariaDB status values |

```php
BuildInfo::class => factory(fn (FrameworkConfig $config): BuildInfo => BuildInfo::fromEnvironment(
    $config->getEnvironment(),
    'https://github.com/owner/repo',
)),
ServerRuntime::class => factory(fn (): ServerRuntime => ServerRuntime::fromEnvironment()),
```

Call `DatabaseInfoReader::read()` on every request; do not keep its result in a singleton.

The image has to provide:

- `APP_VERSION` (`X.Y.Z`) and `APP_REVISION` in the environment, both empty for an unreleased build;
- Caddy's version, which PHP cannot see, in a file:

```dockerfile
RUN frankenphp version > /etc/frankenphp-version
```
