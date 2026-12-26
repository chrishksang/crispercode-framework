# Upgrading

## From 0.6.0 to 0.6.1

Nothing has to change to deploy it. Check the app if it does one of these:

- **Calls `login()` or `attemptLogin()` for a user who is already logged in**, as after a password change or to confirm a password. Without `$rememberMe` the browser is no longer remembered. To keep it as it is, pass `$authService->getCurrentSessionSeries() !== null` as `$rememberMe`.
- **Calls `login()` while another user is logged in.** That user's encryption key is no longer passed on, so `getEncryptionKey()` returns `null`.
- **Catches exceptions from `attemptLogin()` or `login()`.** An earlier login in that browser is now always gone, its remember-me cookie included.
- **Catches exceptions from `logout()`.** The user is now logged out in that browser, but [tokens may not have been revoked](docs/authentication.md#earlier-logins-in-the-same-browser).
- **Calls `logout()` after `session_write_close()`.** The user stays logged in, as before, but the PHP warning is now a logged one. Call it before the session is closed.
- **Builds remember-me cookies in its tests.** A cookie whose series is not 64 lowercase hexadecimal characters, as `createToken()` makes them, is ignored.

## From 0.5.5 to 0.6.0

For changes in earlier 0.5.x versions, see the [releases](https://github.com/chrishksang/crispercode-framework/releases).

### 1. Configure, before deploying

| If the app | Do this | Otherwise |
|---|---|---|
| **is behind a reverse proxy, load balancer, CDN or tunnel** | **Set `TRUSTED_PROXIES`, and `CLIENT_IP_HEADER` if the proxy sends one. See [Trusted proxies](docs/configuration.md#trusted-proxies)** | **All visitors share one login lockout: anyone's failed logins can lock everyone out. Only a logged warning says so** |
| sets `ENVIRONMENT` | Use `production`, `staging`, `test` or `development`, exactly | The app does not start |
| is served over plain HTTP, as in local development | Set `ENVIRONMENT=development` | Nobody stays logged in |
| runs as `staging` | Give it a writable cache directory, cleared on deploy: templates are now cached as in production | Every page fails, or old templates are served |
| sends verification emails, or already has a `BASE_URL` | Set [`BASE_URL`](docs/configuration.md#base-url), in development too | Anything that has `EmailVerificationService` injected fails, console commands and tests included. A malformed value stops the app |
| uses `SesEmailService` or the AWS SDK | `composer require aws/aws-sdk-php:^3.371.4` | The service cannot be built: `Class "Aws\Ses\SesClient" not found` |

`ENVIRONMENT` is now also read with `getenv()`. An app that ran as `production` because the variable was visible only there takes its real value. The other variables are read only from `$_ENV` and `$_SERVER`. An app that builds `FrameworkConfig` itself has to pass `trustedProxies`, `clientIpHeader` and `baseUrl`.

PHP needs the `mbstring` extension, and MeekroDB has to be 3.1.6 or later.

### 2. Change the code

**Middleware**

- `RequestResetMiddleware` is required with `CsrfMiddleware`. Without it, one request that renders a template too early can make every later one on that worker thread fail with a 500. Add it [straight after the guard](docs/workers.md#resetting-between-requests), and remove code that empties Twig's globals.
- `CsrfMiddleware` no longer takes a logger. Remove `->constructorParameter('logger', ...)` from its definition, or the container cannot build it.
- `AuthMiddleware` takes an `IpAddressHelper` as its third argument. Autowiring handles it; a definition that builds it by hand has to pass it, or every route that uses it fails.
- The Twig global `csp_nonce` now belongs to the framework, even if the app does not use its CSP middleware. An app that provides one through a Twig extension's `getGlobals()` gets an empty value, and its inline scripts are blocked. Set it with `addGlobal()` after `TwigFactory::create()`, or rename it. It cannot be one of `RequestResetMiddleware`'s `globalDefaults`.

**Client addresses**

- `IpAddressHelper::getClientIp()` is no longer static. Inject the helper, which PHP-DI can autowire.
- `X-Forwarded-For` is read from the right, private addresses in it count, and `X-Real-IP` is read only as the configured header.
- Forwarded headers are read from the PSR-7 request. Tests that set `HTTP_*` server params have to use `withHeader()`.

**Verification emails**

- `sendVerificationEmail()` no longer takes a base URL. Remove the argument, and any code that built it from the request.
- `resendVerificationEmail()` is gone: a typed address can match an account in many spellings, which defeats a limit per address. Look the user up and call `sendVerificationEmail()`, [with a limit](docs/authentication.md#limiting-other-actions).
- `EmailVerificationService` takes `FrameworkConfig` as its last argument. Autowiring handles it.

**Logins**

- `attemptLogin()` no longer calls `login()`. Code in an override of `login()` has to run from `attemptLogin()` too.
- `AuthService::findUserByEmail()` returns `null` for a malformed address. Validate the format before using it to check whether an address is taken.
- `LoginAttemptManager` stores and counts an IPv6 client by its /64 network. Code that reads `login_attempts.ip_address` has to look up `IpAddressHelper::rateLimitKey($ip)`. Code that passes the manager or `AuthService` something other than an IP address, such as a hash, has to pass the address, or all its clients share one count.
- A subclass of `AuthService` with its own constructor has to pass on the new optional `requireVerifiedEmail`, if the app uses it.
- `isRegistrationAllowed()` and `getRecentRegistrationCount()` are deprecated, and PHP says so on every call: they count logins. Use [`ThrottleEventManager`](docs/authentication.md#limiting-other-actions).

**Queue**

- A job whose worker dies on its last attempt becomes `failed` when its reservation times out, instead of being retried without limit. Keep `queue:work --timeout` longer than the longest job, or one that is still running can be marked failed.
- A timed-out job is claimed ahead of pending jobs of lower priority.
- A completed job no longer keeps the `error` of an earlier attempt.
- `QueueJobManager` takes a `LoggerInterface` as its third argument. Autowiring handles it; a definition that builds it by hand has to pass it.
- A worker that overran its timeout can no longer change a job another worker has taken over. If `queue:work` logs the warning `Job no longer held by this worker`, instead of `Job completed` or `Job failed`, raise `--timeout`.
- `complete()`, `fail()` and `release()` of `QueueBackendInterface` take the `QueueJobData` from `claim()` instead of the job id, and return `false`, not an exception, if the worker no longer holds the job or it is gone. `fail()` has no `$maxAttempts`: the job's own `max_attempts` applies. Update code that calls or implements them.
- `markCompleted()`, `markFailed()` and `releaseJob()` of `QueueJobManager` return the same `bool` and write only their own columns. They act only on a job that is being processed: to retry a failed job or cancel a pending one, update its row with a query.
- Do not `save()` a job that a worker holds: it writes every column, and can take the job back from a worker that has taken it over. Update other columns with a query.

**Overridden methods**

- Repeat `#[\SensitiveParameter]` where the app overrides a framework method that has it, or implements `EmailServiceInterface`. PHP does not inherit it.

### 3. Check log and Sentry rules

- Logged exceptions have `path` in place of `uri`, without the host and query string. Update processors, filters and alerts that use `uri`. **One that removes secrets has to cover `path`**, which can still hold them.
- A 404 or 405 is a `notice` named `Not found` or `Method not allowed`. It was an `error` named `Unhandled exception`, with a `message` and `trace` that are gone.
- Sentry events carry no query strings.
- Outside development and tests, traces no longer show function arguments.

### 4. Test

- Run the [worker stack test](docs/workers.md#testing-the-apps-stack) against the app's real middleware.
- Behind a proxy, test that two clients get two addresses through the app's own proxy settings.

### 5. Deploy

1. Deploy the framework with the configuration above. Logging in works before the schema is synced.
2. Run `schema:sync`. It creates `throttle_events` and adds an index to `login_attempts`. Run from the new release before switching traffic to it, one deploy is enough.
3. Only then deploy code that uses `ThrottleEventManager`, and schedule [its cleanup](docs/authentication.md#cleaning-up).

IP lockouts of IPv6 clients that are running at the time are forgotten.

### New, and optional

- [Content Security Policy](docs/content-security-policy.md) with a nonce per request. Start with report-only.
- [Requiring a verified email](docs/authentication.md#requiring-a-verified-email).
- [Limits on registering, resending and other actions](docs/authentication.md#limiting-other-actions).
