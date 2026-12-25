# Content Security Policy

`ContentSecurityPolicyMiddleware` sends a `Content-Security-Policy` header with a nonce made for each request. The default policy is:

```
default-src 'self'; script-src 'self' 'nonce-…'; style-src 'self' 'unsafe-inline'; img-src 'self' data:;
connect-src 'self'; font-src 'self'; object-src 'none'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'
```

Inline scripts run only with the nonce. Inline event handlers (`onclick="…"`, htmx's `hx-on`) never run.

## Adding it

Add it last, after the error middleware. In the wrong place it fails every request. That is only so with the framework's `ErrorMiddleware`: inside another one, error pages silently lack the header.

Remove any `Content-Security-Policy` that a reverse proxy sets on responses from PHP. It would replace this one or be enforced as well, and block the page's scripts. Set the header in the proxy only for what PHP does not serve, such as static files.

## Rolling it out

Start with report-only, which blocks nothing and reports to the browser console:

```php
ContentSecurityPolicyMiddleware::class => \DI\autowire()
    ->constructorParameter('reportOnly', true),
```

Put the nonce on inline scripts, move inline handlers to `addEventListener`, watch the reports, then remove the switch. To collect reports, add a `report-uri` directive that points at an endpoint of the app's own.

## Using the nonce

```twig
<script nonce="{{ csp_nonce }}">…</script>
```

A controller reads it with `$request->getAttribute(ContentSecurityPolicyMiddleware::REQUEST_ATTRIBUTE)`.

- Keep scripts with a nonce out of cached HTML: the next response has another nonce.
- An HTML fragment fetched into a page is governed by the page's nonce, not its own.
- Do not call Twig's `resetGlobals()`, which can bring back an earlier request's nonce.
- If the view does not come from `TwigFactory`, register the global where it is built: `$twig->getEnvironment()->addGlobal('csp_nonce', '')`.

## Changing the policy

```php
ContentSecurityPolicyMiddleware::class => \DI\autowire()
    ->constructorParameter(
        'policy',
        // A factory, because PHP-DI cannot compile a definition that holds an object
        \DI\factory(static fn (): ContentSecurityPolicy => ContentSecurityPolicy::defaults()
            ->withAdded('img-src', 'https:')                            // add to a directive
            ->with('font-src', "'self'", 'https://fonts.example.com')   // replace or create one
            ->without('form-action'))
    ),
```

Keywords keep their single quotes: `"'self'"`. A misspelt directive name is not detected, and browsers ignore it.

A controller can set the header itself to replace the policy for one response. It then has to include the nonce.

### Nonces for styles

Set the constructor parameter `nonceStyles` to `true` to stop allowing all inline styles. Then:

- every `<style>` needs the nonce, including any that a library injects, as htmx does for its indicators;
- `style="…"` attributes stop applying, unless the policy has `->with('style-src-attr', "'unsafe-inline'")`.
