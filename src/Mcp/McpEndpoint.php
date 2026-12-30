<?php

declare(strict_types=1);

namespace CrisperCode\Mcp;

use CrisperCode\Config\FrameworkConfig;
use CrisperCode\Entity\McpConnection;
use CrisperCode\Entity\User;
use CrisperCode\EntityFactory;
use CrisperCode\EntityManager\McpConnectionManager;
use CrisperCode\EntityManager\UserRoleManager;
use CrisperCode\Utils\TraceArguments;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Slim\Psr7\Factory\ResponseFactory;

/**
 * Answers everything sent to the app's MCP address, always in JSON.
 *
 * It must run instead of the app's Slim app, not inside it: see docs/mcp.md.
 */
class McpEndpoint implements RequestHandlerInterface
{
    public const PATH = '/mcp';

    /**
     * @param bool $requireVerifiedEmail The same as for AuthService.
     */
    public function __construct(
        private readonly McpConnectionManager $connections,
        private readonly UserRoleManager $userRoles,
        private readonly EntityFactory $entityFactory,
        private readonly McpServer $server,
        private readonly LoggerInterface $logger,
        FrameworkConfig $config,
        private readonly bool $requireVerifiedEmail
    ) {
        TraceArguments::hideWhereDeployed($config->getEnvironment());
    }

    /**
     * Compares the text as sent: a URL parser takes "//other/mcp" for this path too, and Slim does not.
     *
     * @param string $requestUri `$_SERVER['REQUEST_URI']`
     */
    public static function matches(string $requestUri): bool
    {
        return explode('?', $requestUri, 2)[0] === self::PATH;
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $caller = $this->authenticate($request);
            $response = $caller === null ? $this->unauthorised() : $this->server->handle($request, $caller);
        } catch (\Throwable $e) {
            $this->logger->error('MCP request failed', ['exception' => $e]);
            $response = $this->error(500, 'server_error', 'The request failed because of a fault. It has been logged.');
        }

        return $response->withHeader('Cache-Control', 'no-store');
    }

    private function authenticate(ServerRequestInterface $request): ?McpCaller
    {
        if (preg_match('/\ABearer +(\S+)\z/i', trim($request->getHeaderLine('Authorization')), $matches) !== 1) {
            return null;
        }

        $connection = $this->connections->authenticate($matches[1]);
        if ($connection === null) {
            $inactive = $this->connections->findByKey($matches[1]);

            return $this->reject($inactive?->inactiveReason() ?? 'unknown', $inactive);
        }

        $user = $this->entityFactory->findById(User::class, $connection->userId);
        if (!$user instanceof User) {
            return $this->reject('no such user', $connection);
        }
        if ($this->requireVerifiedEmail && !$user->emailVerified) {
            return $this->reject('email not verified', $connection);
        }

        return new McpCaller($user, $connection, array_values($this->userRoles->getRoles($user->id)));
    }

    private function reject(string $reason, ?McpConnection $connection): null
    {
        $this->logger->warning('MCP key rejected', [
            'reason' => $reason,
            'user_id' => $connection?->userId,
            'connection_id' => $connection?->id,
        ]);

        return null;
    }

    private function unauthorised(): ResponseInterface
    {
        return $this->error(
            401,
            'unauthorized',
            'Send a valid key as "Authorization: Bearer <key>". It may be missing, wrong, expired or revoked.'
        )->withHeader('WWW-Authenticate', 'Bearer');
    }

    private function error(int $status, string $code, string $description): ResponseInterface
    {
        $response = (new ResponseFactory())->createResponse($status)->withHeader('Content-Type', 'application/json');
        $response->getBody()->write(
            json_encode(['error' => $code, 'error_description' => $description], JSON_THROW_ON_ERROR)
        );

        return $response;
    }
}
