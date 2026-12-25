# Errors and Sentry

## Error responses

`ErrorMiddleware` answers what the app throws: 404 with the app's `404.twig`, 405, or 500 with `error.twig`. Both templates get `title` and `error_code`. In development anything but a 404 or 405 is rethrown.

Add it after all other middleware except `ContentSecurityPolicyMiddleware`.

A client that expects JSON gets `{"error": "Not found"}` or similar, never the exception's message. That is one whose `Accept` header names `application/json` and not `text/html`. Browser `fetch()` does not send that by default, so name the prefix of the app's JSON routes:

```php
ErrorMiddleware::class => \DI\autowire()
    ->constructorParameter('jsonPathPrefixes', ['/api/']),
```

## What is logged

A 404 or 405 is a `notice`; anything else is an `error` named `Unhandled exception`, with its message and trace.

Query strings are left out. These can still put a secret in the log:

- a path segment, such as `/reset/{token}`;
- an exception's message, such as a database error that quotes a value;
- a trace in development, which shows the start of each argument. Elsewhere the framework turns arguments off, except in console commands that do not start Sentry: there `zend.exception_ignore_args` in `php.ini` decides.

## Sentry

Optional. Install the SDK in the app:

```bash
composer require sentry/sentry:^5.0
```

It is configured by `SENTRY_DSN` (empty turns everything off), `SENTRY_TRACES_SAMPLE_RATE` (default 0.2) and `SENTRY_ENABLE_LOGS` (default on). Call `putenv('SENTRY_DSN')` in the app's test bootstrap to unset it, so that tests never report.

In the container definitions:

```php
SentryConfig::class => factory(fn (): SentryConfig => SentryConfig::fromEnvironment()),

// The route resolver names transactions by route pattern and not by URL.
SentryMiddleware::class => factory(fn (App $app): SentryMiddleware => new SentryMiddleware(
    untracedPaths: ['/health'],
    routeResolver: $app->getRouteResolver(),
)),
```

In the bootstrap:

```php
// In the Logger factory:
SentrySetup::pushLogHandlers($logger, $sentry);

// In the MeekroDB factory:
if ($sentry->enabled()) {
    QueryTracing::install($db);
}

// After the container is built:
SentrySetup::init(
    $container->get(SentryConfig::class),
    $container->get(FrameworkConfig::class)->getEnvironment(),
    $container->get(BuildInfo::class)->release('myapp'),
);
```

Add `SentryMiddleware` just before the error middleware, so that it runs directly inside it.

| Class | Does |
|---|---|
| `TracedTwig`, `TracedAuthService` | Replace the view and `AuthService` to trace renders and remember-me logins. Wrap the view last |
| `Tracing` | `transaction()` for console commands and queue jobs, which have no middleware; `span()` and `http()` for work inside one |
| `Console\SentryTestCommand` | `sentry:test [--send]` checks the setup |
| `Console\SentryCheckInCommand` | `sentry:checkin <slug> --status=...` for cron jobs |

Under a worker or in a queue job, call `\Sentry\flush()` after each request or job, or logs are not sent until the process exits.

### What reaches Sentry

Cookies, query strings, the client IP from `REMOTE_ADDR` and bound database values are not sent. The following are. Sentry filters some by name (`token`, `key`, `auth` and similar), but not all:

- request headers, so also `X-Forwarded-For`, and headers that hold a whole URL, such as htmx's `HX-Current-URL`;
- the request body, on errors;
- in development, function arguments in traces, unless marked `#[\SensitiveParameter]`;
- exception messages, unfiltered;
- with logs on, each log record's context, unfiltered.

`SentrySetup::init()` takes no extra options. To send less, do what it does yourself: if there is a DSN, call `TraceArguments::hideWhereDeployed($environment)`, then `\Sentry\init()` with the array from `SentryConfig::toOptions()`, changing its `data_collection` (`http_headers`, `stack_frame_variables`).
