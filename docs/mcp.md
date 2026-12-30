# Tools for AI assistants (MCP)

An app can offer its features as tools to Claude and any other client of the [Model Context Protocol](https://modelcontextprotocol.io). The framework provides the endpoint, personal keys, permissions, a rate limit and a call log. The app provides the tools, and a page where users manage their keys.

```bash
composer require mcp/sdk:^0.10.0
php bin/console schema:sync
```

## Writing a tool

```php
final class ListPosts implements McpToolInterface
{
    public function __construct(private readonly PostFinder $posts)
    {
    }

    public function definition(): McpToolDefinition
    {
        return new McpToolDefinition(
            name: 'list_posts',
            title: 'List posts',
            description: 'Lists the user\'s posts, newest first. Use get_post for the full text.',
            properties: [
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'default' => 20],
            ],
        );
    }

    public function call(array $arguments, McpCaller $caller): array
    {
        return ['posts' => $this->posts->forUser($caller->user->id, $arguments['limit'])];
    }
}
```

- **Return only what the caller may see.** The framework checks the tool's scope and role, not which rows it reads.
- **Take the user from `$caller`, never from `AuthService` or `$_SESSION`,** also in the services a tool calls. Under a worker those can still hold the last visitor.
- Arguments have been checked against `properties`, and top-level defaults are filled in.
- Throw `McpToolError` to tell the assistant what to do instead. Any other exception is logged, and the assistant is told only that the tool failed.
- Keep results small, with a limit and a way to get more: clients cap the size of a result.

## Permissions

A connection has scopes, chosen by the user. A tool names one in `scope`, and optionally roles in `anyRole`:

```php
new McpToolDefinition(
    name: 'delete_post',
    title: 'Delete a post',
    description: 'Deletes one of the user\'s posts for good.',
    properties: ['id' => ['type' => 'integer']],
    required: ['id'],
    scope: McpScope::WRITE,
    anyRole: [Roles::ADMIN, Roles::ROOT],
    destructive: true,
);
```

Assistants see only the tools they may use. Scopes and roles are read on every request, so a change applies at once. One scope does not include another: give a connection both `McpScope::READ` and `McpScope::WRITE` for both. An app can add scopes of its own, such as `analyse`.

## Wiring

```php
McpConnectionManager::class => \DI\autowire()
    ->constructorParameter('keyPrefix', 'myapp'),
McpServer::class => \DI\autowire()
    ->constructorParameter('name', 'myapp')
    ->constructorParameter('title', 'My App')
    ->constructorParameter('version', '1.0.0')
    ->constructorParameter('instructions', 'My App holds the user\'s posts.')
    ->constructorParameter('tools', [\DI\get(ListPosts::class)]),
McpEndpoint::class => \DI\autowire()
    ->constructorParameter('requireVerifiedEmail', false),   // the same as for AuthService
```

Clients have no session and no CSRF token, so the endpoint cannot go through the app's middleware. Choose between the two before starting a session:

```php
if (McpEndpoint::matches($_SERVER['REQUEST_URI'])) {
    $request = ServerRequestCreatorFactory::create()->createServerRequestFromGlobals();
    (new ResponseEmitter())->emit($container->get(McpEndpoint::class)->handle($request));
} else {
    session_start();
    $app->run();
}
```

Under a worker, make that choice [inside the loop](workers.md#database-connections), after `beforeRequest()`.

Do not put the endpoint in a Slim app with `ErrorMiddleware`. Under a worker, its error pages would show the last visitor's [Twig globals](workers.md#twig-globals), CSRF token included.

## Keys

```php
['connection' => $connection, 'key' => $key] = $connections->create(
    $user->id,
    name: 'Claude',
    scopes: [McpScope::READ],
    expiresInDays: 90,
);
```

Show the key once: only its hash is stored. Clients send it as `Authorization: Bearer <key>`.

- `listForUser()` and `revoke()` are for the user's own page. Its forms need the usual CSRF check.
- Call `revokeAllForUser()` when an account is closed, or its password is reset because someone else had it. Logging out does not revoke keys.
- All times are UTC.

## Limits and the log

Each user can make 60 calls a minute over all their connections; `maxCallsPerMinute` changes that. A tool that costs money needs a limit of its own, for example ten a day:

```php
if (!$this->throttle->recordIfAllowed('analyse', 'user:' . $caller->user->id, maxEvents: 10, minutes: 1440)) {
    throw new McpToolError('The limit of ten a day is reached. Try again tomorrow.');
}
```

`$this->throttle` is a `ThrottleEventManager`. Its `cleanupOldEvents()` must keep rows for at least that long.

`mcp_calls` holds which tool was called, when, for how long and how it ended, but not its arguments. `McpCallManager::recentForUser()` reads it. Nothing deletes old rows by itself: schedule `McpCallManager::cleanupOldCalls()`.

These go to the app's log, and to Sentry if its logs are on, with the user's and connection's ids:

| Message | Level | Also holds |
|---|---|---|
| `MCP tool called` | info | the tool, `outcome` (`ok`, `refused` or `failed`) and `duration_ms` |
| `MCP call over the limit` | warning | the tool |
| `MCP key rejected` | warning | `reason` (`unknown`, `revoked`, `expired`, `no such user` or `email not verified`). `unknown` has no ids |

A request without a key is not logged.

With Sentry on, an error report can [include the request body](errors-and-sentry.md#what-reaches-sentry), and so a tool's arguments.
