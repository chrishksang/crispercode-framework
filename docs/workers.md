# Long-running workers

Under FrankenPHP worker mode the container is built once and serves many requests. Some services would then carry one visitor's state to the next: the CSRF guard, the logged-in user and Twig's globals.

## Resetting between requests

`RequestResetMiddleware` clears that state. An app that uses `CsrfMiddleware` has to add it, straight after the guard:

```php
$app->add(CsrfMiddleware::class);
$app->add(Guard::class);
$app->add(RequestResetMiddleware::class);
$app->add(ErrorMiddleware::class);
```

Let PHP-DI autowire it, and start the session before the request reaches it.

### Twig globals

Declare a default for every Twig global the app sets per request. It should suit a page rendered before the app's own code has run, such as an error page:

```php
RequestResetMiddleware::class => \DI\autowire()
    ->constructorParameter('globalDefaults', [
        'is_logged_in' => false,
        'is_admin' => false,
    ]),
```

A global left out keeps the last visitor's value, and cannot be set at all once something else has rendered first.

If anything can render before this middleware has run, such as a middleware added outside it, also add the globals where the view is built:

```php
$twig = TwigFactory::create($config);
$twig->getEnvironment()->addGlobal('is_logged_in', false);
```

Do not empty Twig's globals in the worker loop.

## Database connections

A worker thread keeps one connection, and every query fails once the server has closed it. Call `DatabaseReconnector` first thing in the loop, before anything that may query:

```php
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

It replaces a connection that was lost, or has been idle for five seconds. The request that finds the connection lost still fails. Call it nowhere else, since it ends an open transaction.

A liveness probe can retry once: if its query fails and `dropLostConnection()` returns `true`, run the query again.

## Testing the app's stack

One test catches most wiring mistakes, including a missing or misplaced `RequestResetMiddleware` or `ContentSecurityPolicyMiddleware`:

```php
public function testStackKeepsSessionsApartUnderAWorker(): void
{
    $this->expectNotToPerformAssertions();   // the checks throw

    (new WorkerStackAssertions(
        static fn (): App => buildApp(),   // the same code index.php uses
        formUri: '/login',                 // a public page with a CSRF-protected form
        postUri: '/login',
    ))->assertAll();
}
```

`buildApp()` must be the app's real wiring, not a copy, so move it out of the front controller into a function that both call. The app's own Twig globals and its logged-in user are not covered: test those with the harness.

### Several requests through one app

`MultiRequestHarness` sends requests from different visitors through one app:

```php
$harness = new MultiRequestHarness($app);
$alice = $harness->newSessionId();
$bob = $harness->newSessionId();

$form = $harness->get('/login', $alice);
$response = $harness->post('/login', $fieldsFromAlicesForm, $bob);
self::assertSame(400, $response->getStatusCode());

$harness->close();
```

It simulates one worker thread and does not replace a smoke test against the real server. Where it differs from PHP:

- an unknown session ID is accepted, where production would replace it;
- `$_FILES` is empty: put uploads on a PSR-7 request and pass it to `request()`;
- there is no `HTTP_COOKIE` in `$_SERVER`;
- output must be buffered, as it is under PHPUnit.

### PHPStan rule

The framework ships a rule that reports a reset middleware that is missing or added before the guard. `phpstan/extension-installer` enables it; otherwise include it, and analyse the file that has the `add()` calls:

```neon
includes:
    - vendor/crispercode/framework/extension.neon
```

It reads only an unbroken run of plain `add()` calls, so no error is not proof: keep the test above. An app that resets the guard some other way puts `// @phpstan-ignore crispercode.middlewareOrder.resetMissing` on the guard's line.
