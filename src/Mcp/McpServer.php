<?php

declare(strict_types=1);

namespace CrisperCode\Mcp;

use CrisperCode\Entity\McpCall;
use CrisperCode\EntityManager\McpCallManager;
use InvalidArgumentException;
use Mcp\Schema\Content\TextContent;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Schema\ServerCapabilities;
use Mcp\Schema\Tool;
use Mcp\Schema\ToolAnnotations;
use Mcp\Server\ClientGateway;
use Mcp\Server\Handler\ToolHandlerInterface;
use Mcp\Server\Server;
use Mcp\Server\Transport\Http\Middleware\PassthroughMiddleware;
use Mcp\Server\Transport\StreamableHttpTransport;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\StreamFactory;

/**
 * Answers MCP requests with the tools the caller may use.
 *
 * Keep mcp/sdk's types in this class and McpSdkLogger: its minor releases can break the API.
 */
class McpServer
{
    private const MAX_BODY_BYTES = 1024 * 1024;

    /** @var array<string, array{McpToolDefinition, McpToolInterface}> */
    private array $tools = [];

    /**
     * @param string $name Identifies the app to clients, such as "myapp".
     * @param string $title The app's name for people.
     * @param string $instructions Tells the assistant what the app holds and how to use its tools together.
     * @param iterable<McpToolInterface> $tools
     * @param int $maxCallsPerMinute For each user, over all their connections.
     *
     * @throws InvalidArgumentException If two tools have the same name.
     */
    public function __construct(
        private readonly McpCallManager $calls,
        private readonly LoggerInterface $logger,
        private readonly string $name,
        private readonly string $title,
        private readonly string $version,
        private readonly string $instructions,
        iterable $tools,
        private readonly int $maxCallsPerMinute = 60
    ) {
        foreach ($tools as $tool) {
            $definition = $tool->definition();
            if (isset($this->tools[$definition->name])) {
                throw new InvalidArgumentException("Two MCP tools are named {$definition->name}.");
            }
            $this->tools[$definition->name] = [$definition, $tool];
        }
    }

    public function handle(ServerRequestInterface $request, McpCaller $caller): ResponseInterface
    {
        $logger = new McpSdkLogger($this->logger);

        // Built per request: which tools exist depends on the caller.
        $builder = Server::builder()
            ->setServerInfo($this->name, $this->version, title: $this->title)
            ->setInstructions($this->instructions)
            ->setLogger($logger)
            ->setCapabilities(new ServerCapabilities(tools: true, resources: false, prompts: false));

        foreach ($this->tools as [$definition, $tool]) {
            if ($caller->mayUse($definition)) {
                $builder->add(self::describe($definition), $this->handler($definition, $tool, $caller));
            }
        }

        // Replaces the SDK's default, which allows only localhost to stop DNS rebinding. That attack gains
        // nothing here: a browser does not send the key by itself.
        return $builder->build()->run(new StreamableHttpTransport(
            $request,
            new ResponseFactory(),
            new StreamFactory(),
            $logger,
            [new PassthroughMiddleware()],
            self::MAX_BODY_BYTES
        ));
    }

    private static function describe(McpToolDefinition $definition): Tool
    {
        $schema = [
            'type' => 'object',
            'properties' => $definition->properties,
            'additionalProperties' => false,
        ];
        if ($definition->required !== []) {
            $schema['required'] = $definition->required;
        }

        return new Tool(
            $definition->name,
            $definition->title,
            $schema,
            $definition->description,
            new ToolAnnotations(
                $definition->title,
                readOnlyHint: $definition->isReadOnly(),
                destructiveHint: $definition->destructive,
                openWorldHint: false
            )
        );
    }

    private function handler(McpToolDefinition $definition, McpToolInterface $tool, McpCaller $caller): ToolHandlerInterface
    {
        $run = fn (array $arguments): CallToolResult => $this->call($definition, $tool, $arguments, $caller);

        return new class ($run) implements ToolHandlerInterface {
            /**
             * @param \Closure(array<string, mixed>): CallToolResult $run
             */
            public function __construct(private readonly \Closure $run)
            {
            }

            public function execute(array $arguments, ClientGateway $gateway): CallToolResult
            {
                return ($this->run)($arguments);
            }
        };
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function call(
        McpToolDefinition $definition,
        McpToolInterface $tool,
        array $arguments,
        McpCaller $caller
    ): CallToolResult {
        $call = $this->calls->start($caller->connection, $definition->name, $this->maxCallsPerMinute);
        if ($call === null) {
            $this->logger->warning('MCP call over the limit', [
                'tool' => $definition->name,
                'user_id' => $caller->user->id,
                'connection_id' => $caller->connection->id,
            ]);

            return self::error('Too many calls. Wait a minute, then try again.');
        }

        $outcome = McpCall::OUTCOME_FAILED;
        $startedAt = hrtime(true);

        try {
            $json = json_encode(
                $tool->call($definition->arguments($arguments), $caller),
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
            );
            $outcome = McpCall::OUTCOME_OK;

            return CallToolResult::success([new TextContent($json)]);
        } catch (McpToolError $e) {
            $outcome = McpCall::OUTCOME_REFUSED;

            return self::error($e->getMessage());
        } catch (\Throwable $e) {
            $this->logger->error('MCP tool failed', ['tool' => $definition->name, 'exception' => $e]);

            return self::error('The tool failed because of a fault in ' . $this->title . '. It has been logged.');
        } finally {
            $this->finish($call, $outcome, intdiv(hrtime(true) - $startedAt, 1_000_000));
        }
    }

    /**
     * Does not throw: told that a finished call failed, the assistant could repeat what it changed.
     */
    private function finish(McpCall $call, string $outcome, int $durationMs): void
    {
        try {
            $this->calls->finish($call, $outcome, $durationMs);
        } catch (\Throwable $e) {
            $this->logger->error('MCP call not saved', ['tool' => $call->tool, 'exception' => $e]);
        }

        $this->logger->info('MCP tool called', [
            'tool' => $call->tool,
            'outcome' => $outcome,
            'duration_ms' => $durationMs,
            'user_id' => $call->userId,
            'connection_id' => $call->connectionId,
        ]);
    }

    private static function error(string $message): CallToolResult
    {
        return CallToolResult::error([new TextContent($message)]);
    }
}
