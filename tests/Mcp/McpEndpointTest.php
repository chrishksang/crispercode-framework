<?php

declare(strict_types=1);

namespace Tests\CrisperCode\Mcp;

use CrisperCode\Config\FrameworkConfig;
use CrisperCode\Database\SchemaManager;
use CrisperCode\Entity\McpCall;
use CrisperCode\Entity\McpConnection;
use CrisperCode\Entity\User;
use CrisperCode\Entity\UserRole;
use CrisperCode\EntityFactory;
use CrisperCode\EntityManager\McpCallManager;
use CrisperCode\EntityManager\McpConnectionManager;
use CrisperCode\EntityManager\UserRoleManager;
use CrisperCode\Enum\Roles;
use CrisperCode\Mcp\McpCaller;
use CrisperCode\Mcp\McpEndpoint;
use CrisperCode\Mcp\McpScope;
use CrisperCode\Mcp\McpServer;
use CrisperCode\Mcp\McpToolDefinition;
use CrisperCode\Mcp\McpToolError;
use MeekroDB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Tests\CrisperCode\Fixtures\RecordingLogger;

/**
 * Sends real MCP messages, in both protocol versions, through the endpoint and the SDK.
 */
class McpEndpointTest extends TestCase
{
    private const HANDSHAKE = '2025-11-25';
    private const MODERN = '2026-07-28';

    private MeekroDB $db;
    private McpConnectionManager $connections;
    private McpCallManager $calls;
    private UserRoleManager $roles;
    private RecordingLogger $logger;
    private User $user;

    protected function setUp(): void
    {
        $this->db = createTestDatabase();
        $schemaManager = new SchemaManager($this->db);
        $schemaManager->setQuiet(true);
        foreach ([User::class, UserRole::class, McpConnection::class, McpCall::class] as $entity) {
            $schemaManager->syncTable($entity);
        }

        $entityFactory = new EntityFactory($this->db);
        $this->connections = new McpConnectionManager($this->db, $entityFactory);
        $this->calls = new McpCallManager($this->db, $entityFactory);
        $this->roles = new UserRoleManager($this->db, $entityFactory);
        $this->logger = new RecordingLogger();
        $this->user = \TestDataFactory::createUser($this->db);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function protocols(): iterable
    {
        yield 'handshake' => [self::HANDSHAKE];
        yield 'modern' => [self::MODERN];
    }

    public function testAClientCanInitialise(): void
    {
        $result = $this->json($this->send($this->key(), 'initialize', [
            'protocolVersion' => self::HANDSHAKE,
            'capabilities' => new \stdClass(),
            'clientInfo' => ['name' => 'test', 'version' => '1'],
        ]))['result'];

        $this->assertSame(self::HANDSHAKE, $result['protocolVersion']);
        $this->assertSame('demo', $result['serverInfo']['name']);
        $this->assertSame('How to use it.', $result['instructions']);
        $this->assertSame(['tools'], array_keys($result['capabilities']));
    }

    #[DataProvider('protocols')]
    public function testAToolRunsAsTheKeysUser(string $protocol): void
    {
        $response = $this->send($this->key(), 'tools/call', ['name' => 'greet', 'arguments' => ['who' => 'Zoë']], $protocol);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        $this->assertSame(
            '{"hello":"Zoë","user":' . $this->user->id . '}',
            $this->json($response)['result']['content'][0]['text']
        );

        $call = $this->calls->recentForUser($this->user->id)[0];
        $this->assertSame('greet', $call->tool);
        $this->assertSame(McpCall::OUTCOME_OK, $call->outcome);
        $this->assertNotNull($call->durationMs);
        $this->assertSame(
            [[
                'level' => 'info',
                'message' => 'MCP tool called',
                'context' => [
                    'tool' => 'greet',
                    'outcome' => McpCall::OUTCOME_OK,
                    'duration_ms' => $call->durationMs,
                    'user_id' => $this->user->id,
                    'connection_id' => $call->connectionId,
                ],
            ]],
            $this->logger->records
        );
    }

    #[DataProvider('protocols')]
    public function testOnlyToolsForTheScopeAndRoleAreListed(string $protocol): void
    {
        $this->assertSame(['greet', 'refuse', 'break'], $this->toolNames($this->key(), $protocol));
        $this->assertSame(['delete_thing'], $this->toolNames($this->key([McpScope::WRITE]), $protocol));

        $key = $this->key([McpScope::READ, 'analyse']);
        $this->assertNotContains('analyse', $this->toolNames($key, $protocol));

        $this->roles->assignRole($this->user->id, Roles::ADMIN);
        $this->assertContains('analyse', $this->toolNames($key, $protocol));

        $this->roles->removeRole($this->user->id, Roles::ADMIN);
        $this->assertNotContains('analyse', $this->toolNames($key, $protocol));
    }

    #[DataProvider('protocols')]
    public function testAToolOutsideTheScopeCannotBeCalled(string $protocol): void
    {
        $response = $this->send($this->key(), 'tools/call', ['name' => 'delete_thing', 'arguments' => []], $protocol);

        $this->assertArrayHasKey('error', $this->json($response));
        $this->assertSame([], $this->calls->recentForUser($this->user->id));
        $this->assertSame([], $this->logger->records);
    }

    public function testToolsAreAnnotated(): void
    {
        $tools = $this->json($this->send($this->key([McpScope::READ, McpScope::WRITE]), 'tools/list'))['result']['tools'];
        $byName = array_column($tools, null, 'name');

        $this->assertTrue($byName['greet']['annotations']['readOnlyHint']);
        $this->assertFalse($byName['delete_thing']['annotations']['readOnlyHint']);
        $this->assertTrue($byName['delete_thing']['annotations']['destructiveHint']);
        $this->assertSame(['who'], $byName['greet']['inputSchema']['required']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function badArguments(): iterable
    {
        yield 'missing' => [[]];
        yield 'wrong type' => [['who' => 7]];
        yield 'unknown' => [['who' => 'you', 'other' => 1]];
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[DataProvider('badArguments')]
    public function testArgumentsThatDoNotMatchAreRefused(array $arguments): void
    {
        $body = $this->json($this->send($this->key(), 'tools/call', ['name' => 'greet', 'arguments' => $arguments]));

        $this->assertSame(-32602, $body['error']['code']);
        $this->assertSame([], $this->calls->recentForUser($this->user->id));
    }

    public function testTheAssistantReadsWhyAToolRefused(): void
    {
        $result = $this->json($this->send($this->key(), 'tools/call', ['name' => 'refuse', 'arguments' => []]))['result'];

        $this->assertTrue($result['isError']);
        $this->assertSame('Pick another.', $result['content'][0]['text']);
        $this->assertSame(McpCall::OUTCOME_REFUSED, $this->calls->recentForUser($this->user->id)[0]->outcome);
        $this->assertSame('refused', $this->logger->records[0]['context']['outcome']);
    }

    public function testAnUnexpectedFailureIsLoggedAndNotRevealed(): void
    {
        $response = $this->send($this->key(), 'tools/call', ['name' => 'break', 'arguments' => []]);

        $this->assertTrue($this->json($response)['result']['isError']);
        $this->assertStringNotContainsString('secret detail', (string) $response->getBody());
        $this->assertSame(['MCP tool failed'], $this->logger->messages('error'));
        $this->assertSame(McpCall::OUTCOME_FAILED, $this->calls->recentForUser($this->user->id)[0]->outcome);
    }

    public function testTheRateLimitCoversAllOfAUsersConnections(): void
    {
        $endpoint = $this->endpoint(maxCallsPerMinute: 2);
        $call = ['name' => 'greet', 'arguments' => ['who' => 'x']];
        $isError = fn (string $key): bool
            => $this->json($this->send($key, 'tools/call', $call, endpoint: $endpoint))['result']['isError'] ?? false;

        $this->assertFalse($isError($this->key()));
        $this->assertFalse($isError($this->key()));
        $this->assertTrue($isError($this->key()));
        $this->assertSame(['MCP call over the limit'], $this->logger->messages('warning'));
        $this->assertCount(2, $this->calls->recentForUser($this->user->id));

        $other = \TestDataFactory::createUser($this->db);
        $this->assertFalse($isError($this->connections->create($other->id, 'Other', [McpScope::READ], 1)['key']));

        $this->db->query('UPDATE mcp_calls SET created_at = %s', gmdate('Y-m-d H:i:s', time() - 61));
        $this->assertFalse($isError($this->key()));
    }

    public function testWithoutAValidKeyNothingIsServedAndTheReasonIsLogged(): void
    {
        ['connection' => $revoked, 'key' => $revokedKey]
            = $this->connections->create($this->user->id, 'Old', [McpScope::READ], null);
        $this->connections->revoke($this->user->id, $revoked->id);
        ['connection' => $expired, 'key' => $expiredKey]
            = $this->connections->create($this->user->id, 'Older', [McpScope::READ], 1);
        $this->db->query(
            'UPDATE mcp_connections SET expires_at = %s WHERE id = %i',
            gmdate('Y-m-d H:i:s', time() - 1),
            $expired->id
        );

        foreach ([null, 'nonsense', 'mcp_' . str_repeat('0', 64), $revokedKey, $expiredKey] as $key) {
            $response = $this->send($key, 'tools/list');
            $this->assertSame(401, $response->getStatusCode());
            $this->assertSame('Bearer', $response->getHeaderLine('WWW-Authenticate'));
            $this->assertArrayNotHasKey('result', $this->json($response));
        }

        $userId = $this->user->id;
        $this->assertSame(array_fill(0, 4, 'MCP key rejected'), $this->logger->messages('warning'));
        $this->assertSame(
            [
                ['reason' => 'unknown', 'user_id' => null, 'connection_id' => null],
                ['reason' => 'unknown', 'user_id' => null, 'connection_id' => null],
                ['reason' => 'revoked', 'user_id' => $userId, 'connection_id' => $revoked->id],
                ['reason' => 'expired', 'user_id' => $userId, 'connection_id' => $expired->id],
            ],
            array_column($this->logger->records, 'context')
        );
    }

    public function testADeletedUsersKeyStopsWorking(): void
    {
        $key = $this->key();
        $this->db->query('DELETE FROM users WHERE id = %i', $this->user->id);

        $this->assertSame(401, $this->send($key, 'tools/list')->getStatusCode());
        $this->assertSame('no such user', $this->logger->records[0]['context']['reason']);
    }

    public function testAnUnverifiedUserIsRefusedIfTheAppAsks(): void
    {
        $key = $this->key();
        $endpoint = $this->endpoint(requireVerifiedEmail: true);

        $this->db->query('UPDATE users SET email_verified = 0');
        $this->assertSame(401, $this->send($key, 'tools/list', endpoint: $endpoint)->getStatusCode());
        $this->assertSame('email not verified', $this->logger->records[0]['context']['reason']);
        $this->assertSame(200, $this->send($key, 'tools/list')->getStatusCode());

        $this->db->query('UPDATE users SET email_verified = 1');
        $this->assertSame(200, $this->send($key, 'tools/list', endpoint: $endpoint)->getStatusCode());
    }

    public function testAStreamIsNotOffered(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', 'https://app.example/mcp')
            ->withHeader('Authorization', 'bearer ' . $this->key());

        $this->assertSame(405, $this->endpoint()->handle($request)->getStatusCode());
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function requestUris(): iterable
    {
        yield 'path' => ['/mcp', true];
        yield 'query' => ['/mcp?x=1', true];
        yield 'another path to Slim' => ['//evil/mcp', false];
        yield 'absolute' => ['https://app.example/mcp', false];
        yield 'below' => ['/mcp/x', false];
        yield 'longer' => ['/mcpx', false];
        yield 'trailing slash' => ['/mcp/', false];
    }

    #[DataProvider('requestUris')]
    public function testOnlyTheExactPathMatches(string $requestUri, bool $matches): void
    {
        $this->assertSame($matches, McpEndpoint::matches($requestUri));
    }

    public function testAnUnknownMethodIsAnsweredWithoutAPage(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('PROPFIND', 'https://app.example/mcp')
            ->withHeader('Accept', 'text/html');

        $this->assertSame(401, $this->endpoint()->handle($request)->getStatusCode());

        $response = $this->endpoint()->handle($request->withHeader('Authorization', 'Bearer ' . $this->key()));
        $this->assertSame(405, $response->getStatusCode());
        $this->assertStringNotContainsString('html', $response->getHeaderLine('Content-Type'));
    }

    public function testAFaultIsLoggedAndAnsweredInJson(): void
    {
        $key = $this->key();
        $this->db->query('DROP TABLE mcp_connections');

        $response = $this->send($key, 'tools/list');

        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame('server_error', $this->json($response)['error']);
        $this->assertStringNotContainsString('mcp_connections', (string) $response->getBody());
        $this->assertSame(['MCP request failed'], $this->logger->messages('error'));
    }

    public function testAFinishedCallSucceedsEvenIfItCannotBeLogged(): void
    {
        $this->db->query("CREATE TRIGGER locked BEFORE UPDATE ON mcp_calls BEGIN SELECT RAISE(ABORT, 'locked'); END");

        $body = $this->json($this->send($this->key(), 'tools/call', ['name' => 'greet', 'arguments' => ['who' => 'x']]));

        $this->assertFalse($body['result']['isError'] ?? false);
        $this->assertStringContainsString('hello', $body['result']['content'][0]['text']);
        $this->assertSame(['MCP call not saved'], $this->logger->messages('error'));
    }

    public function testTwoToolsCannotShareAName(): void
    {
        $tool = new FixtureTool(new McpToolDefinition('same', 'Same', 'Same.'), static fn (): array => []);

        $this->expectException(\InvalidArgumentException::class);
        new McpServer($this->calls, $this->logger, 'demo', 'Demo', '1', '', [$tool, $tool]);
    }

    /**
     * @param list<string> $scopes
     */
    private function key(array $scopes = [McpScope::READ]): string
    {
        return $this->connections->create($this->user->id, 'Test', $scopes, 1)['key'];
    }

    /**
     * @return list<string>
     */
    private function toolNames(string $key, string $protocol): array
    {
        return array_column($this->json($this->send($key, 'tools/list', [], $protocol))['result']['tools'], 'name');
    }

    /**
     * @param array<string, mixed> $params
     */
    private function send(
        ?string $key,
        string $method,
        array $params = [],
        string $protocol = self::HANDSHAKE,
        ?McpEndpoint $endpoint = null
    ): ResponseInterface {
        $request = (new ServerRequestFactory())->createServerRequest('POST', 'https://app.example/mcp')
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Accept', 'application/json, text/event-stream')
            ->withHeader('MCP-Protocol-Version', $protocol);
        if ($key !== null) {
            $request = $request->withHeader('Authorization', 'Bearer ' . $key);
        }
        if ($protocol === self::MODERN) {
            $request = $request->withHeader('Mcp-Method', $method);
            if (isset($params['name'])) {
                $request = $request->withHeader('Mcp-Name', $params['name']);
            }
            $params['_meta'] = [
                'io.modelcontextprotocol/protocolVersion' => $protocol,
                'io.modelcontextprotocol/clientInfo' => ['name' => 'test', 'version' => '1'],
                'io.modelcontextprotocol/clientCapabilities' => new \stdClass(),
            ];
        }
        if (($params['arguments'] ?? null) === []) {
            $params['arguments'] = new \stdClass();
        }

        $request->getBody()->write((string) json_encode(
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params === [] ? new \stdClass() : $params]
        ));
        $request->getBody()->rewind();

        return ($endpoint ?? $this->endpoint())->handle($request);
    }

    /**
     * @return array<string, mixed>
     */
    private function json(ResponseInterface $response): array
    {
        return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }

    private function endpoint(int $maxCallsPerMinute = 60, bool $requireVerifiedEmail = false): McpEndpoint
    {
        $tools = [
            new FixtureTool(
                new McpToolDefinition('greet', 'Greet', 'Says hello.', ['who' => ['type' => 'string']], ['who']),
                static fn (array $arguments, McpCaller $caller): array
                    => ['hello' => $arguments['who'], 'user' => $caller->user->id]
            ),
            new FixtureTool(
                new McpToolDefinition('refuse', 'Refuse', 'Refuses.'),
                static fn (): array => throw new McpToolError('Pick another.')
            ),
            new FixtureTool(
                new McpToolDefinition('break', 'Break', 'Breaks.'),
                static fn (): array => throw new \RuntimeException('secret detail')
            ),
            new FixtureTool(
                new McpToolDefinition('delete_thing', 'Delete', 'Deletes.', scope: McpScope::WRITE, destructive: true),
                static fn (): array => ['deleted' => true]
            ),
            new FixtureTool(
                new McpToolDefinition('analyse', 'Analyse', 'Costs money.', scope: 'analyse', anyRole: [Roles::ADMIN]),
                static fn (): array => []
            ),
        ];

        return new McpEndpoint(
            $this->connections,
            $this->roles,
            new EntityFactory($this->db),
            new McpServer(
                $this->calls,
                $this->logger,
                'demo',
                'Demo',
                '1.0.0',
                'How to use it.',
                $tools,
                $maxCallsPerMinute
            ),
            $this->logger,
            new FrameworkConfig('/tmp', environment: FrameworkConfig::ENVIRONMENT_TEST),
            $requireVerifiedEmail
        );
    }
}
