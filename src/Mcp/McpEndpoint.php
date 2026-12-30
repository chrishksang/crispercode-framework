<?php

declare(strict_types=1);

namespace CrisperCode\Mcp;

use CrisperCode\Entity\User;
use CrisperCode\EntityFactory;
use CrisperCode\EntityManager\McpConnectionManager;
use CrisperCode\EntityManager\UserRoleManager;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ResponseFactory;

/**
 * The app's MCP address. Checks the personal key in the Authorization header, then hands over to McpServer.
 *
 * Route to it outside the CSRF guard and the session: see docs/mcp.md.
 */
class McpEndpoint implements RequestHandlerInterface
{
    /**
     * @param bool $requireVerifiedEmail Set it if AuthService has it.
     */
    public function __construct(
        private readonly McpConnectionManager $connections,
        private readonly UserRoleManager $userRoles,
        private readonly EntityFactory $entityFactory,
        private readonly McpServer $server,
        private readonly bool $requireVerifiedEmail = false
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $caller = $this->authenticate($request);

        $response = $caller === null ? $this->unauthorised() : $this->server->handle($request, $caller);

        return $response->withHeader('Cache-Control', 'no-store');
    }

    private function authenticate(ServerRequestInterface $request): ?McpCaller
    {
        // The scheme is case-insensitive.
        if (preg_match('/\ABearer +(\S+)\z/i', trim($request->getHeaderLine('Authorization')), $matches) !== 1) {
            return null;
        }

        $connection = $this->connections->authenticate($matches[1]);
        if ($connection === null) {
            return null;
        }

        $user = $this->entityFactory->findById(User::class, $connection->userId);
        if (!$user instanceof User || ($this->requireVerifiedEmail && !$user->emailVerified)) {
            return null;
        }

        return new McpCaller($user, $connection, array_values($this->userRoles->getRoles($user->id)));
    }

    private function unauthorised(): ResponseInterface
    {
        $response = (new ResponseFactory())->createResponse(401)
            ->withHeader('WWW-Authenticate', 'Bearer')
            ->withHeader('Content-Type', 'application/json');
        $response->getBody()->write(json_encode([
            'error' => 'unauthorized',
            'error_description' => 'Send a valid key as "Authorization: Bearer <key>". It may be missing, wrong,'
                . ' expired or revoked.',
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

        return $response;
    }
}
