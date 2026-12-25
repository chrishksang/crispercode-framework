<?php

declare(strict_types=1);

namespace Tests\CrisperCode\Twig;

use CrisperCode\Config\FrameworkConfig;
use CrisperCode\Middleware\CsrfMiddleware;
use CrisperCode\Twig\TwigFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Csrf\Guard;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Slim\Views\Twig;

class TwigFactoryTest extends TestCase
{
    public function testCsrfGlobalExistsAsSoonAsTheViewIsCreated(): void
    {
        $globals = $this->createTwig()->getEnvironment()->getGlobals();

        self::assertSame(
            [
                'keys' => ['name' => 'csrf_name', 'value' => 'csrf_value'],
                'name' => null,
                'value' => null,
            ],
            $globals['csrf'] ?? null
        );
        self::assertSame('production', $globals['app_environment'] ?? null);
    }

    public function testCspNonceGlobalExistsAndIsEmptyAsSoonAsTheViewIsCreated(): void
    {
        $globals = $this->createTwig()->getEnvironment()->getGlobals();

        self::assertSame('', $globals['csp_nonce'] ?? null);
    }

    public function testCsrfGlobalCanBeSetAfterARender(): void
    {
        $twig = $this->createTwig();
        // Rendering initialises Twig; from here on it only accepts updates to globals it already has.
        $twig->render(new Response(), 'error.twig', ['title' => 'Oops', 'error_code' => 500]);

        $csrf = [
            'keys' => ['name' => 'csrf_name', 'value' => 'csrf_value'],
            'name' => 'csrf123',
            'value' => 'secret',
        ];
        $twig->getEnvironment()->addGlobal('csrf', $csrf);

        self::assertSame($csrf, $twig->getEnvironment()->getGlobals()['csrf']);
        $form = (string) $twig->render(new Response(), 'form.twig')->getBody();
        self::assertStringContainsString('<input type="hidden" name="csrf_name" value="csrf123">', $form);
        self::assertStringContainsString('<input type="hidden" name="csrf_value" value="secret">', $form);
    }

    public function testCsrfGlobalFollowsTheRequestAfterTheGuardFailurePageWasRenderedFirst(): void
    {
        $twig = $this->createTwig();
        $responseFactory = new ResponseFactory();
        $storage = [];
        $guard = new Guard($responseFactory, 'csrf', $storage);
        $guard->setPersistentTokenMode(true);
        $guard->setFailureHandler(
            fn (ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface =>
                $twig->render($responseFactory->createResponse(400), 'error.twig', [
                    'title' => 'That form has expired',
                    'error_code' => 400,
                ])
        );
        $requests = new ServerRequestFactory();
        $next = $this->createMock(RequestHandlerInterface::class);
        $next->method('handle')->willReturn(new Response());

        // The first thing this environment renders is the guard's failure page.
        $next->expects($this->once())->method('handle');
        $rejected = $guard->process($requests->createServerRequest('POST', '/submit'), $next);
        self::assertSame(400, $rejected->getStatusCode());
        self::assertStringContainsString('That form has expired', (string) $rejected->getBody());

        // The next request passes the guard and reaches CsrfMiddleware.
        $csrfMiddleware = new CsrfMiddleware($twig, $guard);
        $afterGuard = new class ($csrfMiddleware, $next) implements RequestHandlerInterface {
            public function __construct(
                private readonly CsrfMiddleware $csrfMiddleware,
                private readonly RequestHandlerInterface $next,
            ) {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return ($this->csrfMiddleware)($request, $this->next);
            }
        };
        $guard->process($requests->createServerRequest('GET', '/form'), $afterGuard);

        $csrf = $twig->getEnvironment()->getGlobals()['csrf'] ?? null;
        self::assertIsArray($csrf);
        self::assertSame(['name' => 'csrf_name', 'value' => 'csrf_value'], $csrf['keys']);
        self::assertSame($guard->getTokenName(), $csrf['name']);
        self::assertSame($guard->getTokenValue(), $csrf['value']);
        self::assertNotEmpty($csrf['name']);
        self::assertNotEmpty($csrf['value']);
        self::assertTrue($guard->validateToken($csrf['name'], $csrf['value']));
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function templateCacheProvider(): array
    {
        return [
            'production' => ['production', true],
            'staging' => ['staging', true],
            'test' => ['test', false],
            'development' => ['development', false],
        ];
    }

    #[DataProvider('templateCacheProvider')]
    public function testCompiledTemplatesAreCachedOnlyWhereTheAppIsDeployed(string $environment, bool $cached): void
    {
        $twig = TwigFactory::create(new FrameworkConfig(
            rootPath: __DIR__,
            environment: $environment,
            templatesPath: __DIR__ . '/../Fixtures/templates/worker-mode',
            cachePath: '/nonexistent/twig-cache',
        ));

        self::assertSame($cached ? '/nonexistent/twig-cache' : false, $twig->getEnvironment()->getCache());
    }

    private function createTwig(): Twig
    {
        $twig = TwigFactory::create(new FrameworkConfig(
            rootPath: __DIR__,
            environment: 'production',
            templatesPath: __DIR__ . '/../Fixtures/templates/worker-mode',
        ));
        // Production compiles templates to disk; the test must not touch the filesystem.
        $twig->getEnvironment()->setCache(false);

        return $twig;
    }
}
