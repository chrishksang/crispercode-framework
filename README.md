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

A full run also creates the table that `DatabaseCacheBackend` stores its entries in, if it does not exist yet. That table is keyed on `name` rather than an auto-increment `id`, so it is not an entity and is not altered once created. It is left out when `--skip-framework` or `--entity` is given; pass `--skip-framework --with-cache-table` to skip the framework entities but still create it.

### Environment variables (optional)

If you prefer, you can configure these settings via environment variables:

- `DB_DRIVER`, `DB_HOST`, `DB_NAME`, `DB_USER`, `DB_PASSWORD`, `DB_PORT`
- `DB_DSN` (overrides the above)
- `TRUSTED_PROXIES`, `CLIENT_IP_HEADER` (see [Client IP address and trusted proxies](#client-ip-address-and-trusted-proxies))

Legacy `MYSQL_*` variables are also supported.

`FrameworkConfig::fromEnvironment()` also reads `ENVIRONMENT`, `SYSTEM_MASTER_KEY` and `BASE_URL`. It looks for each variable in `$_ENV`, then `$_SERVER`; for `ENVIRONMENT` alone it then tries `getenv()`. Ask the config for the environment, not `getenv('ENVIRONMENT')`, so the app and the framework cannot disagree about it.

### Environments

The environment is one of `FrameworkConfig::ENVIRONMENTS`, compared exactly:

| Value | Session cookie `Secure` | Error details shown | Log level | Compiled templates cached |
|---|---|---|---|---|
| `production` | yes | no | info | yes |
| `staging` | yes | no | info | yes |
| `test` | yes | no | info | no |
| `development` | no | yes | debug | no |

- Unset or empty `ENVIRONMENT` means `production`.
- Any other value, such as `Production`, `prod`, `dev` or `testing`, throws `InvalidArgumentException` when the config is built.
- Use `isDevelopment()` to decide whether to relax a safeguard. `isProduction()` is false for `staging`; use it for what only the live site does.

**To serve the app over plain HTTP (a LAN address, a hostname such as `http://myapp.test`), set `ENVIRONMENT=development`.** Elsewhere the session cookie is `Secure`, so the browser does not send it back over HTTP: login appears to succeed but the next page is logged out, and every form fails its CSRF check. Some browsers make an exception for `http://localhost` and `http://127.0.0.1`; do not rely on it. The remember-me cookie is `Secure` in every environment, so it does not work over plain HTTP.

Use `SessionConfig::IDLE_LIFETIME_SECONDS` (also `session.gc_maxlifetime`) in anything that collects expired sessions outside PHP's own garbage collection.

### Upgrading to 0.6.0

- An `ENVIRONMENT` outside the four values above throws; it used to run as neither production nor development.
- The session cookie is now `Secure` in `staging` and `test` too; see the note above about plain HTTP.
- `staging` now caches compiled templates. It needs a writable cache path (`rootPath/cache` by default), cleared on deploy; without one every page fails with `Unable to create the cache directory`.
- `fromEnvironment()` now falls back to `getenv()` for `ENVIRONMENT`, so an app that ran as `production` because the variable was only in the process environment, or set with `putenv()`, takes that value instead. A test that calls `putenv('ENVIRONMENT=development')` first gets a development config.

## Base URL

Links that leave the app, such as the one in a verification email, start with a configured base URL. The framework never builds one from the request: the `Host` and `X-Forwarded-Host` headers are chosen by whoever sends the request, so a link derived from them can be pointed at another site.

```php
$config = new FrameworkConfig(
    rootPath: __DIR__,
    appName: 'MyApp',
    baseUrl: 'https://example.com',
);

$config->getBaseUrl(); // "https://example.com"
```

`FrameworkConfig::fromEnvironment()` reads it from `BASE_URL`. An empty `BASE_URL=` counts as not set.

The value must be an absolute `http://` or `https://` URL: a host, optionally a port, optionally a path prefix made of plain segments (`https://example.com/app`). A query string, a fragment, a username or password, whitespace, a backslash, a `.` or `..` segment, or any other scheme is refused with an `InvalidArgumentException` when the config is built, in every environment. A trailing slash is removed and the scheme and host are lowercased. Host labels are ASCII letters, digits and hyphens (an internationalised name goes in as punycode), or the host is an IPv4 or bracketed IPv6 literal; the port is 1 to 65535; path segments are letters, digits and `. _ ~ -`, with no percent-encoding; the whole value is at most 2048 bytes.

A config can be built without a base URL, so an app that sends no links needs none. `getBaseUrl()` then throws a `LogicException`, in development as well as in production, and so does everything that needs the value (`EmailVerificationService::sendVerificationEmail()` and `resendVerificationEmail()`). There is no development default. An app that wants one supplies it itself, for example `BASE_URL=http://localhost:8080` in its development env file. To refuse to start without one, call `getBaseUrl()` in the bootstrap, or check `hasBaseUrl()`.

### Upgrading to 0.6.0

- Set `BASE_URL` (or pass `baseUrl:`) to the public URL of the app in every environment that sends email, development included. A value that is not a plain `http(s)` URL now stops the app when the config is built, so check what each environment has before deploying.
- `EmailVerificationService::sendVerificationEmail(User $user)` and `resendVerificationEmail(string $email)` no longer take a base URL. Remove the argument, and delete any code that worked the URL out from the request.
- The `EmailVerificationService` constructor takes `FrameworkConfig` as a new last argument. A container definition that builds the service by hand has to pass it; an app that lets the container autowire the service, with `FrameworkConfig` as a container entry, needs no change.
- `EmailVerificationTokenManager::formatVerificationUrl()` still takes a base URL as an argument. An app that calls it directly should pass `$config->getBaseUrl()`.

## Client IP address and trusted proxies

`CrisperCode\Utils\IpAddressHelper` gives the client IP address of a request. PHP-DI can autowire it from `FrameworkConfig`. `AuthMiddleware` uses it for the address on remember-me tokens; for a login the app passes the address to `AuthService` itself:

```php
$ip = $ipAddressHelper->getClientIp($request);
$result = $authService->attemptLogin($email, $password, $ip, $rememberMe, $userAgent);
```

Login attempts are counted, and stored in `login_attempts`, under `IpAddressHelper::rateLimitKey($ip)`: an IPv4 address as it is, an IPv6 address as its /64 network (`2001:db8:1:2::/64`), because one subscriber can use any address in it. Logs and remember-me tokens keep the full address. IPv4 visitors who reach an IPv6-only server through a NAT64 translator (`64:ff9b::/96`) all share one key. Use the same key for the app's own limits (see [Rate limits that are not logins](#rate-limits-that-are-not-logins)).

**By default no proxy is trusted.** The client IP is the address of whatever connected to PHP (`REMOTE_ADDR`), and `X-Forwarded-For` and every other forwarded header are ignored, since anyone can send them. An app behind a reverse proxy, a load balancer, a CDN or a tunnel has to say which peers are its proxies:

```php
new FrameworkConfig(
    rootPath: ROOT_PATH,
    trustedProxies: ['172.16.0.0/12', 'fd00::/8'],
    clientIpHeader: 'Cf-Connecting-Ip',   // optional
);
```

`FrameworkConfig::fromEnvironment()` reads the same two settings from `TRUSTED_PROXIES` (comma-separated) and `CLIENT_IP_HEADER`.

- `trustedProxies` lists the addresses or CIDR ranges, IPv4 or IPv6, that PHP sees the proxies connect from. Behind Docker that is the bridge network, not the CDN's published ranges. A malformed entry throws `InvalidArgumentException` when the config is built. An IPv4-mapped IPv6 peer (`::ffff:172.18.0.5`) matches as IPv4; otherwise IPv4 ranges never match IPv6 peers, nor the reverse.
- `clientIpHeader` names one header in which the proxy sends the client address as a single value, such as `Cf-Connecting-Ip` or `X-Real-IP`. Set it only if the proxy overwrites that header on every request, and leave it unset to use `X-Forwarded-For`. `X-Forwarded-For` itself, a server variable name (`HTTP_CF_CONNECTING_IP`), or a header without `trustedProxies` throws `InvalidArgumentException`. If the header is missing, repeated or not exactly one IP address, the peer address is used; `X-Forwarded-For` is not read.
- Without `clientIpHeader`, `X-Forwarded-For` is read from the right and the first entry that is not a trusted proxy is the client. Entries further left were supplied by the client and are never read. An entry that is not a plain IP address (a port, a hostname, an empty item) gives the peer address. If every entry is trusted, the leftmost is returned.

**Anything that connects from a trusted range can claim any address.** Keep `trustedProxies` as narrow as the proxies themselves, and make the app reachable only through them: a container port published on the host can let outside connections arrive from the trusted bridge network. Private addresses are not special: a LAN client is reported as itself, but with `10.0.0.0/8` trusted, `10.0.0.5` sending `X-Forwarded-For: 6.6.6.6` through the proxy is reported as `6.6.6.6`.

Without a valid peer address the result is `IpAddressHelper::UNKNOWN_IP` (`0.0.0.0`) and forwarded headers are not read. That happens under the CLI, and when the web server reaches PHP over a unix socket: every client then shares one key, so rate limiting is not supported there. Addresses are returned in canonical form, IPv4-mapped IPv6 as IPv4.

### Upgrading to 0.6.0

Earlier versions trusted the private IPv4 ranges and Cloudflare's IPv4 ranges without being asked, and took the leftmost `X-Forwarded-For` entry. From 0.6.0 nothing is trusted until it is configured.

**An app behind a proxy that upgrades without setting `trustedProxies` sees every client as the proxy's address.** Nothing fails, but all users share one login rate limit, so anyone's failed logins can lock everyone out, and remember-me tokens record the proxy's address. Set `trustedProxies` (and `clientIpHeader` if the proxy sends one) in the same deploy as the upgrade.

The other breaking changes:

- `IpAddressHelper::getClientIp()` is an instance method; the helper takes `FrameworkConfig` in its constructor. Replace static calls with an injected `IpAddressHelper`.
- `AuthMiddleware` takes `IpAddressHelper` as a third constructor argument. Nothing changes for an app that lets the container autowire it.
- `X-Real-IP` is read only if it is the configured `clientIpHeader`.
- Forwarded values are read from the PSR-7 headers, not the `HTTP_*` server params; tests must set them with `withHeader()`.
- A private or reserved address in `X-Forwarded-For` is no longer skipped.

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

## Email

`CrisperCode\Service\Email\EmailServiceInterface` has two implementations: `LogEmailService` writes each message to the log, and `SesEmailService` sends through Amazon SES. The second needs the AWS SDK, which the app installs itself:

```bash
composer require aws/aws-sdk-php:^3.371.4
```

### Upgrading to 0.6.0

The framework no longer installs `aws/aws-sdk-php`. An app that uses `SesEmailService`, or the SDK directly, has to require it in the same change as the upgrade. Without it, nothing fails until the service is first built, with `Class "Aws\Ses\SesClient" not found`.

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

Everything here reads the SDK's global client and current isolation scope, so nothing needs a Sentry object injected. Sentry 5 drops transactions that end in 301, 305-399 or 401-404 by default.

`SentryConfig::toOptions()` turns off the SDK's collection of user info (the client IP from `REMOTE_ADDR`), cookies, URL query strings, every body but the incoming request's, bound database values, queue data and AI inputs and outputs. An event still carries:

- the request method, and the URL without its query string;
- the request headers other than cookies. A value is filtered only when the header's name is on the SDK's deny list (`Authorization`, anything containing `token`, `key`, `auth`, ...), so `X-Forwarded-For`, which is the client IP behind a proxy, and an app's own headers go out as sent. So do headers that hold a URL, query string included, other than `Referer`: `HX-Current-URL` from htmx, `X-Original-URL` or `X-Forwarded-Uri` from a proxy;
- on an error event, the request body, filtered by field name in the same way;
- stack-frame variables: the arguments of each function in the trace, when `zend.exception_ignore_args` is off. They are filtered by parameter name in the same way, so a secret in an app's own parameter such as `$resetCode` reaches Sentry whole unless the parameter is marked `#[\SensitiveParameter]`. A closure's arguments are sent as `param0`, `param1`, ..., which no name filter matches;
- the exception's message, and those of its previous exceptions, unfiltered. A database error may quote a value.

The SDK's `stack_frame_variables` and `http_headers` data-collection options turn those two off. `SentrySetup::init()` takes no extra options, so an app that needs them adds them to `data_collection` in the array from `toOptions()` and calls `\Sentry\init()` itself. It then has to skip the call when no DSN is set and catch what a malformed one throws, as `SentrySetup::init()` does.

Those options do not apply to Sentry logs, which carry each record's context as it is: for an unhandled exception that is its message and trace (see "Error responses"). Keep `zend.exception_ignore_args` on in production, or set `SENTRY_ENABLE_LOGS=0`.

In the app's test bootstrap, unset `SENTRY_DSN` so a developer's real DSN can never report from a test run.

## Error responses

`CrisperCode\Middleware\ErrorMiddleware` turns what the app throws into a response. Add it last, so that it is the outermost middleware; only `ContentSecurityPolicyMiddleware` (below) goes after it. It renders two templates from the app's template root, each given `title` and `error_code`: `404.twig` for a route that does not exist, and `error.twig` for everything else. If `error.twig` cannot be rendered it falls back to a plain page.

A route that does not exist is answered with 404, and a method the route does not take with 405 and an `Allow` header, in every environment. Any other exception is a 500 in production; in development it is rethrown, so the full error can be seen.

Every exception is logged, in both environments:

| Exception | Level | Message | Context |
|---|---|---|---|
| 404 | `notice` | `Not found` | `status`, `file`, `line`, `path`, `method` |
| 405 | `notice` | `Method not allowed` | `status`, `file`, `line`, `path`, `method` |
| anything else | `error` | `Unhandled exception` | `message`, `file`, `line`, `trace`, `path`, `method` |

`file` and `line` are where the exception was thrown: for a 404 that a controller throws, the controller. `path` leaves out the scheme, host and query string, because a query string carries tokens and search terms. It is logged as received, so a secret in a path segment (`/reset/{token}`), or after a `?` that the client percent-encoded (`/reset%3Ftoken=...`), is still logged. So is the host, if the client puts a full URL in the request line and the web server passes it on. `message` and `trace` are logged as PHP gives them and can also quote request data: a database error may name a value, and a trace shows the first characters of each function's arguments unless `zend.exception_ignore_args` is on.

A client that expects JSON gets `{"error": "<message>"}` in place of a page, with the same status. The message is fixed text (`Not found`, `Method not allowed`, `Internal server error`) and never the exception's own. A request counts as expecting JSON when its `Accept` header names `application/json` and not `text/html`, or when its path starts with a prefix the app configures. Browser `fetch()` sends `Accept: */*` unless told otherwise, so an app with JSON routes should name their prefix:

```php
use CrisperCode\Middleware\ErrorMiddleware;

ErrorMiddleware::class => \DI\autowire()
    ->constructorParameter('jsonPathPrefixes', ['/api/']),
```

A prefix is compared as written: `/api/` does not match `/apiary`.

### Upgrading to 0.6.0

- The log context has `path` in place of `uri`, and it no longer contains the scheme, host or query string. A 404 or 405 is now a `notice` named `Not found` or `Method not allowed`, with `status`, `file`, `line`, `path` and `method` and no `message` or `trace`; it was an `error` named `Unhandled exception`. Log processors, filters and alerts keyed on `uri`, on that message, or on the `error` level for these two cases need updating. A processor that redacted a query string out of `uri` is no longer needed for these records.
- `SentryConfig::toOptions()` turns off `url_query_params`, so the URL and `Referer` header of a Sentry event carry no query string. The SDK's default sent every parameter whose name was not on its deny list.

## Content Security Policy

`CrisperCode\Middleware\ContentSecurityPolicyMiddleware` sends a `Content-Security-Policy` header with a nonce made for each request. The default policy is:

```
default-src 'self'; script-src 'self' 'nonce-…'; style-src 'self' 'unsafe-inline'; img-src 'self' data:;
connect-src 'self'; font-src 'self'; object-src 'none'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'
```

Under it an inline `<script>` runs only with the nonce, and inline event handlers (`onclick="…"`, htmx's `hx-on`) do not run at all.

### Where it goes

Add it last, after the error middleware. Added before it, the 404 and error pages would go out without the header.

```php
use CrisperCode\Middleware\ContentSecurityPolicyMiddleware;

$app->add(CsrfMiddleware::class);
$app->add(Guard::class);
$app->add(RequestResetMiddleware::class);
$app->add(ErrorMiddleware::class);
$app->add(ContentSecurityPolicyMiddleware::class);  // outermost
```

The PHPStan rule below does not check this position. Test it by requesting a page that does not exist and asserting on the header.

`TwigFactory::create()` registers the `csp_nonce` global. An app that builds its view another way has to call `$twig->getEnvironment()->addGlobal('csp_nonce', '')` there; otherwise the middleware throws a `LogicException` if a template was rendered before it first ran.

These responses get no header:

- a response from a middleware added after this one, or from the front controller before the app runs, such as a health check
- an exception that `ErrorMiddleware` rethrows in development
- static files and the web server's own error pages
- a `304 Not Modified`, because a browser may apply its headers to the stored page, which has another nonce

### Using the nonce

```twig
<script nonce="{{ csp_nonce }}">…</script>
```

A controller reads it with `$request->getAttribute(ContentSecurityPolicyMiddleware::REQUEST_ATTRIBUTE)`.

- Keep scripts with a nonce out of cached HTML. The stored page has the old nonce and the new header does not, so they are blocked.
- An HTML fragment fetched into a page (htmx) is governed by the page's policy and nonce, not by those of its own response.
- A page rendered outside the middleware gets an empty nonce, which allows nothing. Do not call Twig's `resetGlobals()`: it can bring back the nonce of an earlier request.

### Changing the policy

Start from the defaults and pass the result in the container definitions. PHP-DI's autowiring leaves optional constructor parameters out, so set them by name:

```php
use CrisperCode\Middleware\ContentSecurityPolicyMiddleware;
use CrisperCode\Security\ContentSecurityPolicy;

ContentSecurityPolicyMiddleware::class => \DI\autowire()
    ->constructorParameter(
        'policy',
        \DI\factory(static fn (): ContentSecurityPolicy => ContentSecurityPolicy::defaults()
            ->withAdded('img-src', 'https:')                            // add sources
            ->withAdded('connect-src', 'https://mercure.example.com')
            ->with('font-src', "'self'", 'https://fonts.example.com')   // replace, or add a directive
            ->without('form-action')                                    // remove
            ->with('report-uri', '/csp-report'))
    ),
```

The factory is needed in a compiled container: PHP-DI cannot compile a definition that holds an object.

- Pass each source as its own argument, keywords with their single quotes: `"'self'"`, `'data:'`.
- `withAdded()` refuses a directive the policy does not have, because creating one ends its fall back to `default-src`. Set it whole, using `with()`.
- `with('upgrade-insecure-requests')` adds a directive that has no value.
- `new ContentSecurityPolicy(['default-src' => ["'self'"], …])` builds a policy from nothing.

An invalid name or source, a keyword without its quotes, and `'none'` next to other sources throw an `InvalidArgumentException`. A misspelt directive name does not: it is sent as written, and browsers ignore it.

Do not put a nonce in the policy; the middleware refuses one. It adds its own to `script-src` and `script-src-elem`, but not to a directive that the policy lacks, or that is `'none'` or has no sources.

To put the nonce in `style-src` and `style-src-elem` as well, set `->constructorParameter('nonceStyles', true)`. Browsers then ignore `'unsafe-inline'` there:

- Every `<style>` needs `nonce="{{ csp_nonce }}"`.
- `style="…"` attributes stop applying, unless the policy has `->with('style-src-attr', "'unsafe-inline'")`.
- A library that injects its own `<style>`, as htmx does for its indicators, needs the nonce or that feature turned off.

A controller that sets `Content-Security-Policy` on its response replaces the policy for that response, and has to include the nonce attribute's value itself if the page has inline scripts. The enforced and report-only headers are independent: setting one does not stop the middleware sending the other.

### Rolling it out report-only first

```php
ContentSecurityPolicyMiddleware::class => \DI\autowire()
    ->constructorParameter('reportOnly', true),
```

The policy is then sent only as `Content-Security-Policy-Report-Only`. Browsers block nothing and report what they would have blocked to the console, and to the policy's `report-uri` or `report-to` if it has one. The framework has no endpoint that collects reports, and `report-to` also needs a `Reporting-Endpoints` header from the app.

Put nonces on the inline scripts, move inline handlers to `addEventListener`, watch the reports, then remove the switch.

### One owner for the header

Remove any `Content-Security-Policy` that a reverse proxy or web server sets on responses from PHP. It would either replace this one, so that the page's nonces match nothing, or add a second, and browsers enforce both. For static files and the server's own error pages, set it in the server.

### Upgrading to 0.6.0

The name `csp_nonce` belongs to the framework, whether or not the app uses the middleware:

- `TwigFactory::create()` registers it as an empty global, which overrides one that a Twig extension provides through `getGlobals()`. An app that sends its own policy this way would render `nonce=""` everywhere, with no error, and its inline scripts would be blocked. Set the value with `addGlobal()` after `TwigFactory::create()`, or rename it.
- It cannot be one of `RequestResetMiddleware`'s `globalDefaults`, which would overwrite the nonce: the constructor throws an `InvalidArgumentException`. Remove the entry.

## Authentication

`CrisperCode\Service\AuthService` handles logins, sessions, remember-me tokens and login rate limiting; `CrisperCode\Middleware\AuthMiddleware` protects routes with it, redirecting anyone who is not logged in to `/login`.

Parameters that carry secrets are marked `#[\SensitiveParameter]`, which hides the value in that method's own stack frame. A function the value is passed on to may still show it, so keep `zend.exception_ignore_args` on in production. PHP does not inherit the attribute: repeat it when you override one of these methods or implement `EmailServiceInterface`.

### Requiring a verified email

By default a user whose email is not verified (`User::$emailVerified`) logs in like any other, and whether to let them is the app's decision. To have the framework refuse them, turn on `requireVerifiedEmail`, the last, optional constructor argument of `AuthService`. PHP-DI's autowiring leaves optional arguments at their defaults, so set it in the definition:

```php
use CrisperCode\Service\AuthService;

AuthService::class => \DI\autowire()
    ->constructorParameter('requireVerifiedEmail', true),
```

`TracedAuthService` takes the same argument: use `\DI\autowire(TracedAuthService::class)`.

With the option on:

- `attemptLogin()` refuses an unverified user whose password was right with `['success' => false, 'error' => '...', 'emailNotVerified' => true]`, so the app can offer to resend the verification email. A wrong password gets the usual answer. The refusal is not recorded as an attempt: it neither counts towards the lockout nor clears earlier failures.
- `attemptRememberMeLogin()` returns `false` for an unverified user, revokes the token and clears the cookie.
- `AuthMiddleware` logs an unverified user out as `logout()` would (session emptied except for the CSRF tokens, its remember-me token revoked, cookie cleared) and redirects to `/login`. The user is read from the database on each request, so a change to `emailVerified` takes effect at once, in both directions.

An app that does its own check after a successful `attemptLogin()` must branch on `emailNotVerified` instead.

Two things are the app's to guard:

- **Resending.** Neither the refused login nor `resendVerificationEmail()` is rate limited, and each resend invalidates the link before it. Limit resends with `ThrottleEventManager` (see [Rate limits that are not logins](#rate-limits-that-are-not-logins)), and do not send one automatically on `emailNotVerified`.
- **Confirming.** If the password was set before the address was verified, do not call `verifyEmail()` on a GET: anyone can register someone else's address, and a click on the emailed link would verify an account that person holds the password to. Have the confirm step ask for the password or set a new one.

`login()` does not check: an unverified user is logged in, and the middleware ends that session at their next request. Routes outside `AuthMiddleware` that read `getUser()` or `isLoggedIn()` are not checked either: there, call `AuthService::logoutIfEmailUnverified()` before any output.

### Upgrading to 0.6.0

- `AuthService::findUserByEmail()` returns `null`, without a query, for an email that is not valid UTF-8, is longer than 254 characters or contains a control character. An app that uses it to check whether an address is taken must validate the format first. `attemptLogin()` treats such an email as invalid credentials: the usual answer, at the usual cost, counted towards the client's lockout.
- `LoginAttemptManager` counts and stores an IPv6 client as its /64 network, also for an app that calls it directly. Lockouts of IPv6 clients that are running at the upgrade are forgotten. An app that reads `login_attempts.ip_address` itself has to look IPv6 addresses up by `IpAddressHelper::rateLimitKey()`. One that calls the manager with a key of its own, such as a hashed address, must pass the IP address instead: every other value shares one count.
- Client addresses are stored in canonical form. One that is neither an IP address nor a network (`2001:db8:1:2::/64`) is recorded as `IpAddressHelper::UNKNOWN_IP` (`0.0.0.0`), and `AuthService` logs a warning. All such clients share one lockout.
- A login's attempts are counted under the email the account is stored with, where the database matched the submitted spelling to an account. `attemptLogin()` now looks the user up before it checks the lockout.
- `AuthService` has a new optional constructor argument, `requireVerifiedEmail`, off by default. Nothing changes until an app turns it on; see "Requiring a verified email". A subclass that overrides the constructor has to pass it on to use it.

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
$app->add(ErrorMiddleware::class);         // outermost, but for ContentSecurityPolicyMiddleware
```

An app that uses `CsrfMiddleware` has to register it; see "Twig globals" below.

Added before the guard instead, it throws a `LogicException` on the first request the guard lets through. Nothing at runtime notices it outside the error middleware, or missing until `CsrfMiddleware` cannot set its global, so keep a test in the app that drives its real middleware stack: `CrisperCode\Testing\WorkerStackAssertions` (below) checks for both. The PHPStan rule below reports it added before the guard, or missing, but not outside the error middleware.

Let PHP-DI autowire it, from the app's `AuthService`, `Guard` and `Slim\Views\Twig` definitions, rather than constructing it by hand. The session must be started before the request reaches it (the worker loop's `session_start()`); otherwise the guard throws and the error middleware reports it. Add it outside worker mode too; there it is a few cheap calls.

The page and form controller bases need no wiring: they clear their memoised entity at the start of each `page()`/`form()` call.

### Database connections

A worker thread keeps one MeekroDB connection for every request it serves. Once the server has closed it (a restart, a `KILL`, `wait_timeout`) every query fails with "2006 MySQL server has gone away". `CrisperCode\Database\DatabaseReconnector` drops the connection between requests when a query found it lost, or when it has gone five seconds without a successful query. The next query opens a new one. A lost connection is recognised by MySQL/MariaDB error number (2006, 2013, 2055, 4031, 1053, 1927); on other drivers only the idle rule applies.

Register it as a container singleton (PHP-DI autowires it from `MeekroDB` and `Psr\Log\LoggerInterface`) and call `beforeRequest()` first thing in the worker loop's handler, before `session_start()` and anything else that may query:

```php
use CrisperCode\Database\DatabaseReconnector;

$handler = static function () use ($app, $container): void {
    $container->get(DatabaseReconnector::class)->beforeRequest();
    session_start();

    try {
        $app->run();
    } finally {
        session_write_close();
    }
};

while (frankenphp_handle_request($handler)) {
    gc_collect_cycles();
}
```

Call it only there: a transaction open on the connection ends with it. Within a request nothing is retried and the request stays on the dead connection, so the request in flight when the connection is lost still fails, as does one that arrives within five seconds of the thread's last successful query on a connection closed in between. Each happens once per thread. A lost connection is logged as a warning with the driver's code and message, an idle drop at debug level.

A liveness probe may retry within its own request: when its query fails, call `dropLostConnection()` and, if it returns `true`, run the query once more. This is safe only for a single read outside a transaction.

### Twig globals

Once Twig has rendered anything it only lets an existing global be updated; adding one throws a `LogicException`. Under a worker the first render can be an error page, before the code that sets a global has run. So at the start of every request the middleware sets `csrf` (field names from the guard, no token) and each global the app declares to its default, which on the first request also registers them. `CsrfMiddleware` and the app's own code then update them with `addGlobal()` as before, with no `try`/`catch` for `LogicException`.

Declare a default for every global the app sets per request, in its container definitions:

```php
use CrisperCode\Middleware\RequestResetMiddleware;

RequestResetMiddleware::class => \DI\autowire()
    ->constructorParameter('globalDefaults', [
        'is_logged_in' => false,
        'is_admin' => false,
    ]),
```

Values can be of any type. Pick defaults that are right for a page rendered before the app's code has run, such as an error page: logged out, not an admin. `csrf` is the framework's and is rejected. A per-request global left out is not reset, and cannot be set at all once something else has rendered first.

Nothing may render a template before the middleware has run once: not while the app boots, and not a middleware added outside it whose failure reaches the error page on the first request. The middleware would then fail every request with a `LogicException` that names the global. To rule that out, also register the globals where the view is built:

```php
$twig = TwigFactory::create($config);
$twig->getEnvironment()->addGlobal('is_logged_in', false);
$twig->getEnvironment()->addGlobal('is_admin', false);
```

`TwigFactory::create()` does this for `csrf`. Code in the worker loop that empties Twig's globals between requests (by resetting the environment's private `globals` property, say) is no longer needed and can be removed.

In an app without the middleware, that code removes the `csrf` global on every request. If the worker thread's first render then comes before `CsrfMiddleware` has run in the same request (the guard's failure page for a form with no token, say), Twig will not take the global afterwards, and `CsrfMiddleware` throws a `LogicException` that names the cause on every later request that gets past the guard. The same happens when the view was not built with `TwigFactory` and something rendered while it had no `csrf` global.

### Checking the order with PHPStan

The framework ships a PHPStan rule that reports a `Slim\App` whose `add()` calls put `RequestResetMiddleware` before the guard or leave it out. With `phpstan/extension-installer` it is already enabled; otherwise include it. Either way, analyse the file that holds the `add()` calls:

```neon
includes:
    - vendor/crispercode/framework/extension.neon
parameters:
    paths:
        - src/public/index.php
```

It judges an unbroken run of `add()` calls on one app variable, each naming a class or passing a typed variable, and says nothing about wiring it cannot follow (another statement between the calls, conditions, loops, arguments that run code, calls in a trait). The errors are `crispercode.middlewareOrder.resetAfterGuard` and `.resetMissing`, the latter when the framework's or Slim's error middleware follows the guard in the same run. An app that resets the guard some other way puts `// @phpstan-ignore crispercode.middlewareOrder.resetMissing` on the guard's line, since an `ignoreErrors` entry is reported as unmatched wherever the rule does not fire.

### Upgrading to 0.6.0

- `RequestResetMiddleware` is required in an app that uses `CsrfMiddleware`. When `CsrfMiddleware` cannot set the `csrf` Twig global it throws a `LogicException`; up to 0.5.x it logged an error and the page's forms had no CSRF fields, so every submission was rejected. Without `RequestResetMiddleware`, the first request that cannot set the global fails, and so does every later one that gets past the guard, even for a route that does not exist, until the worker thread is restarted. The answer is a 500 with `error.twig` (the plain page if that template cannot render without the global) or JSON for a client that expects it; in development the exception is rethrown. Requests the guard rejects are answered as before.
- Not affected: an app with `RequestResetMiddleware` added straight after the guard, and one whose view comes from `TwigFactory::create()` and whose globals are never emptied, though without the middleware its sessions still share CSRF tokens.
- Before deploying, run `WorkerStackAssertions::assertAll()` against the app's real stack ("Checking the app's own stack" below), and PHPStan with the rule above. `crispercode.middlewareOrder.resetMissing` reports a guard without `RequestResetMiddleware`, but only in a stack the rule can read, so no error is not proof. Then remove any worker-loop code that empties Twig's globals.
- `CsrfMiddleware`'s constructor is `__construct(Twig $twig, Guard $guard)`, with no logger: the error middleware logs the failure. Autowired with no definition of its own, nothing changes. Remove a container definition that names the parameter, such as `CsrfMiddleware::class => \DI\autowire()->constructorParameter('logger', ...)`: it fails with PHP-DI's `InvalidDefinition` ("Parameter with name 'logger' could not be found") when the middleware is first resolved. Code that constructs the middleware with a third argument has to drop it.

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

### Checking the app's own stack

`CrisperCode\Testing\WorkerStackAssertions` sends the app's real middleware stack the request sequences that show up mistakes in the wiring described under "Running under a long-running worker". One test is enough:

```php
public function testStackKeepsSessionsApartUnderAWorker(): void
{
    // The checks throw instead of asserting, so PHPUnit would call this test risky.
    $this->expectNotToPerformAssertions();

    $checks = new WorkerStackAssertions(
        static fn (): App => buildApp(),   // container, middleware and routes exactly as index.php builds them
        formUri: '/login',                 // a page any visitor can open, with a CSRF-protected form
        postUri: '/login',                 // where that form posts to
    );

    $checks->assertAll();
}
```

The first argument is a factory for the app's real stack, called afresh for each check; a copy of the `add()` calls kept in the test says nothing about `index.php`. For most apps that means first moving the container, the middleware and the routes out of the front controller into a function that both call, leaving behind the session configuration, `session_start()` and the worker loop.

`assertAll()` checks that forms still work when the first page the app renders is the guard's failure page, that a token is accepted only in the session it was issued to, that the failure page shows no other session's token, and that the reset middleware runs inside the error middleware. A failed check throws `WorkerStackAssertionFailed`, whose message gives the request, the answer and the likely mistake. The constructor's other arguments, documented on it, are for an app that does not answer a rejected form with a 400, or whose worker loop does more per request.

Not covered: the app's own Twig globals and the logged-in user (test those with the harness directly), and more than one worker thread.

## Rate limits that are not logins

`ThrottleEventManager` limits actions such as registering or asking for a verification email again. Login lockout stays in `LoginAttemptManager` and its own table, so neither can use up or trip the other. Each kind of action is counted three ways: per IP key, per subject (what the action is aimed at, usually the email address a message would go to) and in total.

Call `recordIfAllowed()` before acting, and act only when it returns `true`:

```php
use CrisperCode\EntityManager\ThrottleEventManager;
use CrisperCode\Utils\IpAddressHelper;

$ipKey = IpAddressHelper::rateLimitKey($ipAddressHelper->getClientIp($request));

$allowed = $throttleEvents->recordIfAllowed(
    ThrottleEventManager::KIND_REGISTRATION,
    $ipKey,
    $email,
    maxEvents: 5,            // from this IP key
    minutes: 60,
    maxEventsPerSubject: 3,  // for this address, from anywhere
    maxEventsTotal: 30       // for the whole site
);

if (!$allowed) {
    // Answer as the app answers any refused request; nothing was recorded.
}
```

- The kind is one of the `KIND_*` constants or the app's own (`a-z`, `0-9`, `_`, `.`, `-`; up to 32 characters). The window is 1 to 525600 minutes.
- Behind a proxy, set `trustedProxies` first (see [Client IP address and trusted proxies](#client-ip-address-and-trusted-proxies)), or all visitors share one IP key.
- Limits are checked in the order IP key, subject, total. Refused requests are not recorded, so a reached limit clears one window after the oldest counted event. Someone who takes each place as it frees can still hold a subject or the total at its limit.
- Subjects are only trimmed and lower-cased; `user+tag@` and provider-specific equivalents count separately. **An action that looks up an account by email must count under the stored email**, because MySQL matches `víctim@example.com` to `victim@example.com` and each spelling would get its own limit. For a resend, look the account up with `$user = $authService->findUserByEmail($email)`, pass `$user?->email ?? $email` as the subject, and call `resendVerificationEmail($user->email)` only if `$user` is not null, with the same answer to the visitor either way.
- Subjects are stored as an unkeyed SHA-256 digest. Anyone who can read the table can test guessed addresses against it, including ones that never registered, and see the IP key. To prevent that, pass `hash_hmac('sha256', strtolower(trim($email)), $key)` as the subject.
- On MySQL and MariaDB the check and the insert run under a per-kind named lock (`GET_LOCK`), so simultaneous requests cannot overshoot. A request that cannot get the lock within two seconds is refused; pass a PSR-3 logger as the third constructor argument to get a warning when that happens. SQLite and PostgreSQL take no lock and can overshoot.
- `recordIfAllowed()` throws a `LogicException` inside a transaction, where the counts would miss other requests' events. Do not use it with autocommit off: an implicitly opened transaction may not be detected.
- Schedule `ThrottleEventManager::cleanupOldEvents()` and `LoginAttemptManager::cleanupOldAttempts()`, or the tables grow for ever. Use an age at least as long as the longest window the app checks.

### Upgrading to 0.6.0

Run `schema:sync` before deploying app code that uses `ThrottleEventManager`: it creates `throttle_events` and adds the index `idx_login_attempt_ip_time` to `login_attempts`. Logging in works without it.

`LoginAttemptManager::isRegistrationAllowed()` and `getRecentRegistrationCount()` are deprecated: they count login attempts, not registrations. Use `recordIfAllowed()` with `KIND_REGISTRATION`.

## Testing (contributors)

```bash
vendor/bin/phpunit
vendor/bin/phpstan analyse
vendor/bin/phpcs
```

## License

MIT. See [LICENSE](LICENSE).
