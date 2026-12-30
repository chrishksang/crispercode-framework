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
 * The only class that touches mcp/sdk, whose releases still break its API.
 */
class McpServer
{
    public const DEFAULT_MAX_CALLS_PER_MINUTE = 60;

    private const MAX_BODY_BYTES = 1024 * 1024;

    /** @var array<string, array{McpToolDefinition, McpToolInterface}> */
    private array $tools = [];

    /**
     * @param string $name Identifies the app to clients, such as "rns".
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
        private readonly int $maxCallsPerMinute = self::DEFAULT_MAX_CALLS_PER_MINUTE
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
        // Built per request: which tools exist depends on the caller.
        $builder = Server::builder()
            ->setServerInfo($this->name, $this->version, title: $this->title)
            ->setInstructions($this->instructions)
            ->setPaginationLimit(max(1, count($this->tools)))
            ->setLogger(new McpSdkLogger($this->logger))
            ->setCapabilities(new ServerCapabilities(tools: true, resources: false, prompts: false));

        foreach ($this->tools as [$definition, $tool]) {
            if ($caller->mayUse($definition)) {
                $builder->add(self::describe($definition), $this->handler($definition, $tool, $caller));
            }
        }

        // The SDK's own middleware allows only localhost, against pages that reach a local server through the
        // visitor's browser. Here such a page would have no key: browsers do not add one by themselves.
        return $builder->build()->run(new StreamableHttpTransport(
            $request,
            new ResponseFactory(),
            new StreamFactory(),
            new McpSdkLogger($this->logger),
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
            return self::error('Too many calls. Wait a minute, then try again.');
        }

        $outcome = McpCall::OUTCOME_FAILED;
        $startedAt = hrtime(true);

        try {
            $json = json_encode(
                $tool->call($arguments, $caller),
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
            $this->calls->finish($call, $outcome, intdiv(hrtime(true) - $startedAt, 1_000_000));
        }
    }

    private static function error(string $message): CallToolResult
    {
        return CallToolResult::error([new TextContent($message)]);
    }
}
