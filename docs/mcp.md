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
        return ['posts' => $this->posts->forUser($caller->user->id, $arguments['limit'] ?? 20)];
    }
}
```

- **Return only what the caller may see.** The framework checks the tool's scope and role, not which rows it reads.
- Arguments have been checked against `properties`, but defaults are not filled in.
- Throw `McpToolError` to tell the assistant what to do instead. Any other exception is logged, and the assistant is told only that the tool failed.
- Keep results small, with a limit and a way to get more. Claude Code refuses results over 25,000 tokens by default.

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
```

If `AuthService` has `requireVerifiedEmail`, set it on `McpEndpoint` too.

Clients have no session and no CSRF token, so the endpoint cannot go through the app's normal middleware. Give it a Slim app of its own, and choose between the two before starting a session:

```php
$mcp = new App(new ResponseFactory(), $container);
$mcp->add(ErrorMiddleware::class);
$mcp->any('/mcp', McpEndpoint::class);

if (parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) === '/mcp') {
    $mcp->run();
} else {
    session_start();
    $app->run();
}
```

Under a worker, make that choice [inside the loop](workers.md#database-connections), after `beforeRequest()`.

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

Each user can make 60 calls a minute over all their connections; `maxCallsPerMinute` changes that. A tool that costs money needs a limit of its own.

`mcp_calls` holds which tool was called, when, for how long and how it ended, but not its arguments. `McpCallManager::recentForUser()` reads it. Nothing deletes old rows by itself: schedule `McpCallManager::cleanupOldCalls()`.
