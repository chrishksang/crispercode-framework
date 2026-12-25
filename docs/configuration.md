# Configuration

Build `FrameworkConfig` by hand, or with `FrameworkConfig::fromEnvironment()`, which reads:

| Variable | Purpose |
|---|---|
| `ENVIRONMENT` | See [Environments](#environments) |
| `DB_DRIVER`, `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASSWORD` | Database. `MYSQL_HOST`, `MYSQL_PORT`, `MYSQL_DATABASE`, `MYSQL_USER` and `MYSQL_PASSWORD` also work |
| `DB_DSN` | Used in place of the driver, host, port and name |
| `SYSTEM_MASTER_KEY` | Encryption master key |
| `BASE_URL` | See [Base URL](#base-url) |
| `TRUSTED_PROXIES`, `CLIENT_IP_HEADER` | See [Trusted proxies](#trusted-proxies) |

Variables are looked up in `$_ENV`, then `$_SERVER`; `ENVIRONMENT` alone also in `getenv()`. In the app, ask the config for the environment and not `getenv('ENVIRONMENT')`, so the two cannot disagree. The `SENTRY_*` and `APP_*` variables of the other guides are read only with `getenv()`.

## Environments

| Value | Session cookie `Secure` | Error details shown | Log level | Compiled templates cached |
|---|---|---|---|---|
| `production` (default) | yes | no | info | yes |
| `staging` | yes | no | info | yes |
| `test` | yes | no | info | no |
| `development` | no | yes | debug | no |

Any other value, such as `prod` or `Production`, stops the app.

**Clear the template cache (`rootPath/cache` by default) on every deploy**, or old templates keep being served.

Use `isDevelopment()` to decide whether to relax a safeguard. `isProduction()` is false for `staging`.

**To serve the app over plain HTTP (a LAN address, a hostname such as `http://myapp.test`), set `ENVIRONMENT=development`.** Elsewhere the browser does not send the session cookie back: login appears to succeed but the next page is logged out, and every form fails its CSRF check. Some browsers make an exception for `localhost`; do not rely on it. The remember-me cookie is always `Secure`, so it never works over plain HTTP.

## Base URL

Emailed links start with the configured base URL, such as `https://example.com` or `https://example.com/app`. It is never taken from the request, whose `Host` header the sender chooses.

A malformed value stops the app. There is no default, in development either: without one, sending a verification email throws. To refuse to start without it, call `getBaseUrl()` in the bootstrap.

## Trusted proxies

`IpAddressHelper::getClientIp($request)` gives the client's address, which login lockouts and rate limits count by.

**By default no proxy is trusted**, and the client is whatever connected to PHP. An app behind a reverse proxy, load balancer, CDN or tunnel has to name its proxies, or every visitor has the proxy's address and shares one lockout. A warning is logged when that seems to be the case:

```php
new FrameworkConfig(
    rootPath: ROOT_PATH,
    trustedProxies: ['172.16.0.0/12', 'fd00::/8'],   // TRUSTED_PROXIES, comma-separated
    clientIpHeader: 'Cf-Connecting-Ip',              // CLIENT_IP_HEADER, optional
);
```

- **`trustedProxies`**: the addresses or ranges PHP sees the proxies connect from. Behind Docker that is the bridge network, not the CDN's published ranges.
- **`clientIpHeader`**: a header in which the proxy sends the client's address and nothing else. Set it only if the proxy overwrites that header on every request. Without it, `X-Forwarded-For` is read from the right, up to the first address that is not a trusted proxy.
- If the header is missing or unusable, the client gets the proxy's address. That includes a proxy that appends a port to the address, which is not supported.

**Anything that connects from a trusted range can claim any address.** Trust no more than the proxies themselves, and make the app reachable only through them: a container port published on the host can let outside connections arrive from the bridge network.

A web server that reaches PHP over a unix socket gives no address, so every client shares one key and rate limiting does not work.

## Sessions

Call `SessionConfig::configure($config)` before `session_start()`, or none of the framework's cookie settings apply.

`SessionConfig::IDLE_LIFETIME_SECONDS` is how long an unused session is kept. Use it in anything that collects expired sessions outside PHP's own garbage collection.

## Email

`LogEmailService` writes messages to the log. `SesEmailService` sends them through Amazon SES and needs the AWS SDK in the app:

```bash
composer require aws/aws-sdk-php:^3.371.4
```

## Cache table

`schema:sync` also creates the table for `DatabaseCacheBackend`, except with `--skip-framework` or `--entity`. Add `--with-cache-table` to `--skip-framework` to create it all the same. The table is not altered once created.
