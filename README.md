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

## Error responses

`CrisperCode\Middleware\ErrorMiddleware` turns what the app throws into a response. Add it last, so that it is the outermost middleware; only `ContentSecurityPolicyMiddleware` (below) goes after it. It renders two templates from the app's template root, each given `title` and `error_code`: `404.twig` for a route that does not exist, and `error.twig` for everything else. If `error.twig` cannot be rendered it falls back to a plain page.

A route that does not exist is answered with 404, and a method the route does not take with 405 and an `Allow` header, in every environment. Any other exception is a 500 in production; in development it is rethrown, so the full error can be seen. Every exception is logged.

A client that expects JSON gets `{"error": "<message>"}` in place of a page, with the same status. The message is fixed text (`Not found`, `Method not allowed`, `Internal server error`) and never the exception's own. A request counts as expecting JSON when its `Accept` header names `application/json` and not `text/html`, or when its path starts with a prefix the app configures. Browser `fetch()` sends `Accept: */*` unless told otherwise, so an app with JSON routes should name their prefix:

```php
use CrisperCode\Middleware\ErrorMiddleware;

ErrorMiddleware::class => \DI\autowire()
    ->constructorParameter('jsonPathPrefixes', ['/api/']),
```

A prefix is compared as written: `/api/` does not match `/apiary`.

## Content Security Policy

`CrisperCode\Middleware\ContentSecurityPolicyMiddleware` sends a `Content-Security-Policy` header on every response that passes through the middleware stack, with a nonce made for that request. The default policy is:

```
default-src 'self'; script-src 'self' 'nonce-…'; style-src 'self' 'unsafe-inline'; img-src 'self' data:;
connect-src 'self'; font-src 'self'; object-src 'none'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'
```

Under it an inline `<script>` runs only with the nonce, and inline event handlers (`onclick="…"`, htmx's `hx-on`) do not run at all.

### Where it goes

Add it after the error middleware, as the very last `add()`, so that it is the outermost middleware:

```php
use CrisperCode\Middleware\ContentSecurityPolicyMiddleware;

$app->add(CsrfMiddleware::class);
$app->add(Guard::class);
$app->add(RequestResetMiddleware::class);
$app->add(ErrorMiddleware::class);
$app->add(ContentSecurityPolicyMiddleware::class);  // outermost: runs first, sees every response
```

`ErrorMiddleware` renders the 404 and error pages itself, after catching what was thrown inside it. A policy middleware added before it would never see those responses, and they would go out without the header. Outside it, the nonce is made before anything else runs, so an error page carries the header and a matching nonce whichever middleware or controller failed.

What does not pass through the middleware gets no header: a response from a middleware added after it, an exception that `ErrorMiddleware` rethrows in development, a health check the front controller answers before running the app, static files, and the web server's own error pages. A `304 Not Modified` gets none either (see the note on caches below).

The PHPStan rule below does not check this middleware's position; a test that requests a 404 and asserts on the header does. Adding it does not stop the rule judging the rest of the stack, whether it is added by class name as above or as an instance (`$app->add(new ContentSecurityPolicyMiddleware($twig, …))`, or a typed variable).

The view has to know the `csp_nonce` global before it first renders. `TwigFactory::create()` registers it; an app that builds its view some other way calls `$twig->getEnvironment()->addGlobal('csp_nonce', '')` there, or the middleware throws a `LogicException` saying so. `csp_nonce` cannot be one of `RequestResetMiddleware`'s `globalDefaults`: that middleware runs inside this one and would replace the nonce. An app that already lists it there gets an `InvalidArgumentException` when the middleware is built, with or without this middleware in its stack; remove the entry.

### In templates and controllers

```twig
<script nonce="{{ csp_nonce }}">…</script>
```

A controller reads the same value from the request: `$request->getAttribute(ContentSecurityPolicyMiddleware::REQUEST_ATTRIBUTE)`.

The nonce is 18 random bytes, base64-encoded, made inside the request and never kept on the middleware. The Twig global holds it only while the request is inside the middleware and is an empty string the rest of the time, so a page rendered outside the middleware, or by a worker before its next request gets there, renders `nonce=""`, which allows nothing. That holds unless the app calls Twig's `resetGlobals()`: it brings back the value the global had when Twig first initialised, which is a request's nonce if that happened inside the middleware. No header accompanies a page rendered outside the middleware, so the stale value allows nothing either, but do not call it.

A response body stored and sent again keeps the nonce it was rendered with, and the header of the later response has a new one: the inline scripts of a page served from any cache of rendered HTML are blocked. Keep nonce-bearing scripts out of cached pages. For the same reason a `304 Not Modified` is sent without the header: a browser may update the stored response's headers from it, and would pair the stored body with a nonce it does not contain. The same goes for an HTML fragment fetched into a page (htmx): the page's policy governs it, with the nonce of the page's own response.

### Changing the policy

The policy is a `CrisperCode\Security\ContentSecurityPolicy`, an immutable list of directives and their sources. Start from the defaults and pass the result in the container definitions; PHP-DI's autowiring leaves the optional constructor parameters out, so they are set by name:

```php
use CrisperCode\Middleware\ContentSecurityPolicyMiddleware;
use CrisperCode\Security\ContentSecurityPolicy;

ContentSecurityPolicyMiddleware::class => \DI\autowire()
    ->constructorParameter(
        'policy',
        ContentSecurityPolicy::defaults()
            ->withAdded('img-src', 'https:')                            // add sources
            ->withAdded('connect-src', 'https://mercure.example.com')
            ->with('font-src', "'self'", 'https://fonts.example.com')   // replace, or add a directive
            ->without('form-action')                                    // remove
            ->with('report-uri', '/csp-report')
    ),
```

Each source is one argument, and keywords keep their single quotes: `"'self'"`, `'data:'`, `'https://cdn.example.com'`. `new ContentSecurityPolicy(['default-src' => ["'self'"], …])` builds one from an array instead. `withAdded()` only adds to a directive the policy has, since creating one would end its fall back to `default-src`; use `with()` to set a directive whole. `with('upgrade-insecure-requests')` adds a directive that has no value.

A directive name that is not letters, digits and hyphens, and a source that is empty or contains whitespace, `;`, `,`, a control character or anything outside ASCII, throw an `InvalidArgumentException` when the policy is built: no value can end its directive and start another. So does a keyword written without its quotes in a source list (`self` would be read as a host name), and `'none'` next to other sources. Directive names are not checked against a list, so a misspelt one is sent as written and ignored by browsers.

Do not put a nonce in the policy; the middleware refuses one. It adds the request's nonce to `script-src`, and to `script-src-elem` if the policy has it. A policy from which `script-src` was removed is sent without a nonce, and a directive that is exactly `'none'` is sent as written: the nonce would turn it from nothing into whatever carries the nonce.

`style-src` gets the nonce only with `->constructorParameter('nonceStyles', true)`. This is a switch because a nonce in `style-src` makes browsers ignore its `'unsafe-inline'`: every `<style>` then needs `nonce="{{ csp_nonce }}"`, and `style="…"` attributes stop applying. The attributes can be kept with `->with('style-src-attr', "'unsafe-inline'")`. A library that injects a `<style>` element of its own (htmx does, for its indicator styles) has to be given the nonce or have that feature turned off.

A response that already carries the header keeps it, and the middleware adds nothing: a controller that sets `Content-Security-Policy` owns the policy of that response. Two policies on one response are both enforced, so merging could only narrow the controller's, and overwriting would leave no way to serve one route under a different policy. Such a controller builds its header from the nonce attribute if its page has inline scripts. The check is per header name: a controller's `Content-Security-Policy-Report-Only` goes out alongside the middleware's enforced policy, and the other way round.

### Rolling it out report-only first

```php
ContentSecurityPolicyMiddleware::class => \DI\autowire()
    ->constructorParameter('reportOnly', true),
```

The policy is then sent as `Content-Security-Policy-Report-Only` and no enforcing header is sent: browsers block nothing and report what they would have blocked, to the browser console and to the policy's `report-uri` or `report-to` if it has one. The framework has no endpoint that collects reports, and `report-to` also needs a `Reporting-Endpoints` header the app sends itself. Put nonces on the inline scripts, move inline handlers to `addEventListener`, watch the reports, then remove the switch.

### One owner for the header

Only one place may set the header. A reverse proxy or web server that sets its own `Content-Security-Policy` on these responses either replaces this one, and the nonces in the page then match nothing, or adds a second, and browsers enforce both. Remove it there for everything PHP answers. For what PHP does not answer (static files, the server's error pages) the server is the only place that can set one.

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

Added before the guard instead, it throws a `LogicException` on the first request the guard lets through. Nothing at runtime notices it outside the error middleware, or missing altogether, so keep a test in the app that drives its real middleware stack: `CrisperCode\Testing\WorkerStackAssertions` (below) checks for both. The PHPStan rule below reports it added before the guard, or missing; outside the error middleware, only `WorkerStackAssertions` does.

Let PHP-DI autowire it, from the app's `AuthService`, `Guard` and `Slim\Views\Twig` definitions, rather than constructing it by hand. The session must be started before the request reaches it (the worker loop's `session_start()`); otherwise the guard throws and the error middleware reports it. Add it outside worker mode too; there it is a few cheap calls.

The page and form controller bases need no wiring: they clear their memoised entity at the start of each `page()`/`form()` call.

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

In an app without the middleware, that code removes the `csrf` global again, and if the view then renders before `CsrfMiddleware` first runs, Twig will not take it. `CsrfMiddleware` reports that as an error on every request, to its logger or to PHP's error log when it was built without one, and lets the request continue, with forms rendered without their CSRF fields.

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

## Testing (contributors)

```bash
vendor/bin/phpunit
vendor/bin/phpstan analyse
vendor/bin/phpcs
```

## License

MIT. See [LICENSE](LICENSE).
