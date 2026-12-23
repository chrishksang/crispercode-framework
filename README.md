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

## Sentry

`CrisperCode\Sentry` reports errors and traces to [Sentry](https://sentry.io). It is optional: install the SDK in the app to use it.

```bash
composer require sentry/sentry:^5.0
```

| Class | Does |
|---|---|
| `SentryConfig` | Reads `SENTRY_DSN`, `SENTRY_TRACES_SAMPLE_RATE` (default 0.2) and `SENTRY_ENABLE_LOGS` (default on). An empty DSN turns everything off |
| `SentrySetup` | `init()` starts the SDK and never throws; `pushLogHandlers()` sends logged exceptions and log records from a Monolog logger |
| `SentryMiddleware` | Reports uncaught exceptions (5xx only) and opens a transaction per request |
| `Tracing` | `transaction()` for console commands and queue jobs; `span()` and `http()` for work inside one |
| `QueryTracing` | One span per MeekroDB query |
| `TracedTwig`, `TracedAuthService` | Drop-in subclasses that record template renders and remember-me logins as spans |
| `Console\SentryTestCommand` | `sentry:test [--send]`: shows the resolved config and checks the host can reach Sentry |
| `Console\SentryCheckInCommand` | `sentry:checkin <slug> --status=...`: cron check-ins from shell scripts |

Wire it in the app's bootstrap (PHP-DI shown):

```php
use CrisperCode\Sentry\QueryTracing;
use CrisperCode\Sentry\SentryConfig;
use CrisperCode\Sentry\SentryMiddleware;
use CrisperCode\Sentry\SentrySetup;

SentryConfig::class => factory(fn (): SentryConfig => SentryConfig::fromEnvironment()),
// App is the instance Slim's PHP-DI bridge registers; passing its route resolver names
// transactions by route pattern (`GET /notes/{id}`) rather than one per URL.
SentryMiddleware::class => factory(fn (App $app): SentryMiddleware => new SentryMiddleware(
    untracedPaths: ['/health'],
    routeResolver: $app->getRouteResolver(),
)),

// In the MeekroDB factory:
if ($sentry->enabled()) {
    QueryTracing::install($db);
}

// In the Logger factory. Two optional arguments set the minimum levels
// (issues from Warning, logs from Info by default):
SentrySetup::pushLogHandlers($logger, $sentry);

// Optional: wrap the configured view and auth service to trace them.
Twig::class => factory(fn (...): Twig => new TracedTwig($twig)),   // wrap last
AuthService::class => factory(fn (...): AuthService => new TracedAuthService(...)),

// Console commands. The last argument of each overrides the command name.
SentryTestCommand::class => factory(fn (SentryConfig $sentry, BuildInfo $build) =>
    new SentryTestCommand($sentry, $build->environment, $build->release('myapp'))),
SentryCheckInCommand::class => factory(fn (SentryConfig $sentry) =>
    new SentryCheckInCommand($sentry, ['nightly-backup' => new MonitorConfig(...)])),

// After $containerBuilder->build():
SentrySetup::init(
    $container->get(SentryConfig::class),
    $container->get(FrameworkConfig::class)->getEnvironment(),
    $container->get(BuildInfo::class)->release('myapp'),
);
```

Add the middleware directly inside Slim's error middleware, which in Slim means adding it just before:

```php
$app->add(SentryMiddleware::class);
$app->addErrorMiddleware(...);
```

`Tracing::recordPreRequest('worker.boot_ms', $ms)` notes a duration measured before the request's transaction existed, such as worker boot or `session_start()`; the middleware attaches it to the next sampled transaction as data and a tag. Passing `measureSendCost: true` to the middleware records what sending each sampled transaction cost the same way.

Console commands and queue handlers have no middleware, so they open their own transaction:

```php
Tracing::transaction('queue reports:build', 'queue.process', fn () => $this->build($payload));
```

Log records sent through `pushLogHandlers()` are buffered. Under FrankenPHP worker mode or in a queue worker, call `\Sentry\flush()` after each request or job, or they are not delivered until the process exits.

Everything here reads the SDK's global client and current isolation scope, so nothing needs a Sentry object injected. `SentryConfig::toOptions()` keeps data collection close to the SDK 4 default with `send_default_pii` off (no IPs, cookies, query data or response bodies); Sentry 5 also drops transactions that end in 301, 305-399 or 401-404 by default.

In the app's test bootstrap, unset `SENTRY_DSN` so a developer's real DSN can never report from a test run.

## Running under a long-running worker

Under FrankenPHP worker mode the container is built once and its singletons outlive the request. Three of them hold on to the request they first saw: `Slim\Csrf\Guard` binds its token storage to `$_SESSION` when it is constructed, `AuthService` memoises the logged-in user, and the Twig view keeps the globals it was given. Without a reset, every visitor a worker serves shares one set of CSRF tokens, and a page rendered before the app has set its globals again shows the previous request's.

`CrisperCode\Middleware\RequestResetMiddleware` resets all three at the start of each request. It has to run before the guard and inside the error middleware; Slim runs the middleware added last first, so add it straight after the guard:

```php
use CrisperCode\Middleware\CsrfMiddleware;
use CrisperCode\Middleware\ErrorMiddleware;
use CrisperCode\Middleware\RequestResetMiddleware;
use Slim\Csrf\Guard;

$app->add(CsrfMiddleware::class);
$app->add(Guard::class);
$app->add(RequestResetMiddleware::class);  // runs before Guard
$app->add(ErrorMiddleware::class);         // outermost
```

The order is checked: added before the guard instead, the middleware runs too late to reset it, and throws a `LogicException` on the first request the guard lets through. Whether it sits inside the error middleware is not checked. Keep a test in the app that sends requests from more than one session through its real middleware stack; `CrisperCode\Testing\MultiRequestHarness` (below) is made for that.

PHP-DI autowires it from the app's `AuthService`, `Guard` and `Slim\Views\Twig` definitions; let the container build it rather than constructing it by hand. The session must be started before the request reaches it (the worker loop's `session_start()`): if it is not, the guard throws and the error middleware reports it. Add it outside worker mode too; there it is a few cheap calls.

### Twig globals

Twig only lets a global be *updated* once it has rendered anything; adding a new one then throws a `LogicException`. Under a worker the first render can be an error page, long before the code that sets a global has run, so every global that is set per request has to exist beforehand. The middleware takes care of that: at the start of every request it sets the `csrf` global (field names from the guard, no token) and each global the app declares to a default, which on the first request also registers them. `CsrfMiddleware` and the app's own code then update them with `addGlobal()` as before.

An app with per-request globals of its own declares their defaults in its container definitions:

```php
use CrisperCode\Middleware\RequestResetMiddleware;

RequestResetMiddleware::class => \DI\autowire()
    ->constructorParameter('globalDefaults', [
        'is_logged_in' => false,
        'is_admin' => false,
    ]),
```

Values can be of any type. Pick defaults that are right for a page rendered before the app's code has run, such as an error page: logged out, not an admin. `csrf` is the framework's and is rejected there. With the defaults declared, `addGlobal()` calls for these globals need no `try`/`catch` for `LogicException`.

Nothing may render a template before the middleware has run once: not while the app boots, and not a middleware added outside it whose failure reaches the error page on the first request. Twig would then refuse the declared globals, and the middleware fails every request with a `LogicException` that names the global. An app rules that out by also registering its globals where the view is built:

```php
$twig = TwigFactory::create($config);
$twig->getEnvironment()->addGlobal('is_logged_in', false);
$twig->getEnvironment()->addGlobal('is_admin', false);
```

`TwigFactory::create()` does this for `csrf` itself (with the default guard's field names and no token), so the global exists in an app that has not added the middleware, unless that app empties Twig's globals itself between requests (for instance by resetting the environment's private `globals` property), which removes it again until the view has rendered once.

If `CsrfMiddleware` finds that Twig will not take the `csrf` global, it reports an error on every request, to its logger or to PHP's error log when it was built without one, and lets the request continue: pages are served, and forms are rendered without their CSRF fields until the app registers `RequestResetMiddleware` or stops resetting Twig's globals.

## Testing an app across requests

Under FrankenPHP worker mode the container and the Slim app are built once and then serve many requests, each with its own session. State that a singleton keeps from one request is still there for the next visitor, and a test that builds a fresh app per request cannot see it. `CrisperCode\Testing\MultiRequestHarness` runs several simulated requests through one app instance from plain PHPUnit, starting and closing the session around each as the worker loop does:

```php
use CrisperCode\Testing\MultiRequestHarness;

$harness = new MultiRequestHarness($app);   // $app: the Slim app, built once

$alice = $harness->newSessionId();
$bob = $harness->newSessionId();

$form = $harness->get('/login', $alice);
$response = $harness->post('/login', $fieldsFromAlicesForm, $bob);
self::assertSame(400, $response->getStatusCode());

$harness->close();
```

A request with no session ID is a first-time visitor and gets a fresh session; `lastSessionId()` returns it. `sessionData($id)` reads what a session stored, and `request()` takes any PSR-7 request. Sessions are kept in a private temporary directory, no cookies or headers are sent, and session settings and superglobals are put back after each request.

Let the container create services that need an open session (`Slim\Csrf\Guard`, `AuthService`) during a request, as in production. If the app's worker loop does more per request than start and close the session, pass that as the second constructor argument. The harness simulates one worker thread; it does not replace a smoke test against the real server.

Limits to know about:

- Output must be buffered, as PHPUnit does during a test. PHP refuses to change session settings once output has been sent, so a request made after that throws a `RuntimeException` naming where the output started. What the app prints during a request is held until the request's state has been put back and then passed on, so under PHPUnit it reaches the test's output as usual.
- `session.use_strict_mode` is off during a request so that the IDs you choose work. In production, with strict mode on, a cookie naming an unknown ID is replaced by a new one; here it is accepted. An ID that is not a valid session ID, given or in the request's own cookie, throws `InvalidArgumentException`.
- After `session_destroy()`, a `session_start()` in the same request gets a new ID. PHP does the same with strict mode on, as `SessionConfig` sets it; with strict mode off PHP would reuse the ID from the cookie.
- `$_FILES` is empty. PHP accepts only files it received itself (`is_uploaded_file()`, `move_uploaded_file()`), so an upload can be simulated only as PSR-7 uploaded files on a request given to `request()`.
- `$_SERVER` describes the request (method, URI, server params, and its headers as `HTTP_*`, `CONTENT_TYPE` and `CONTENT_LENGTH`) on top of what the test process already had there, such as the environment and `REQUEST_TIME`. There is no `HTTP_COOKIE`; cookies are in `$_COOKIE`. `$_REQUEST` is `$_GET` overlaid with `$_POST`.
- A `session.save_handler` other than `files`, or a handler installed with `session_set_save_handler()`, is used as it is, and what it stores is not cleaned up.

## Testing (contributors)

```bash
vendor/bin/phpunit
vendor/bin/phpstan analyse
vendor/bin/phpcs
```

## License

MIT. See [LICENSE](LICENSE).
