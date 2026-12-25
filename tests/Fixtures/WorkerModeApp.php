<?php

declare(strict_types=1);

namespace Tests\CrisperCode\Fixtures;

use CrisperCode\Config\FrameworkConfig;
use CrisperCode\Entity\User;
use CrisperCode\Middleware\ContentSecurityPolicyMiddleware;
use CrisperCode\Middleware\CsrfMiddleware;
use CrisperCode\Middleware\ErrorMiddleware;
use CrisperCode\Middleware\RequestResetMiddleware;
use CrisperCode\Service\AuthService;
use CrisperCode\Twig\TwigFactory;
use DI\Bridge\Slim\Bridge;
use DI\Container;
use MeekroDB;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use ReflectionProperty;
use RuntimeException;
use Slim\App;
use Slim\Csrf\Guard;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Views\Twig;
use Slim\Views\TwigMiddleware;
use TestDataFactory;
use Throwable;
use Twig\Environment;

/**
 * A minimal app wired the way the apps on this framework are: one container
 * whose Twig view, CSRF guard and AuthService are singletons, the same
 * middleware order, and a themed page when the guard rejects a request.
 *
 * Build it once and drive it with MultiRequestHarness to see how those
 * singletons behave across requests, as under a long-running worker.
 *
 * Both templates print the CSRF fields and the app's own `is_admin` Twig
 * global: the failure page does so the way an error page that extends a base
 * layout with a form in it would.
 */
final class WorkerModeApp
{
    private const string LAST_THROWABLE = 'workerModeApp.lastThrowable';

    /**
     * @param bool $requestReset False leaves RequestResetMiddleware out, as in an app that has not adopted it.
     * @param bool $cspBeforeError Adds the policy middleware too early, inside the error middleware.
     * @param string $environment "development" makes ErrorMiddleware rethrow what it catches.
     *
     * @return App<Container>
     */
    public static function create(
        bool $requestReset = true,
        ?LoggerInterface $logger = null,
        string $environment = 'production',
        bool $csp = false,
        bool $cspBeforeError = false,
    ): App {
        $logger ??= new NullLogger();

        $container = new Container([
            FrameworkConfig::class => \DI\factory(fn (): FrameworkConfig => new FrameworkConfig(
                rootPath: __DIR__,
                environment: $environment,
                appName: 'WorkerModeApp',
                templatesPath: __DIR__ . '/templates/worker-mode',
            )),
            ResponseFactoryInterface::class => \DI\create(ResponseFactory::class),
            LoggerInterface::class => $logger,
            MeekroDB::class => \DI\factory(function (): MeekroDB {
                $db = \createTestDatabase();
                \seedTestDatabase($db);

                return $db;
            }),
            Twig::class => \DI\factory(function (FrameworkConfig $config): Twig {
                $twig = TwigFactory::create($config);
                // Production compiles templates to disk; the fixture must not touch the filesystem.
                $twig->getEnvironment()->setCache(false);

                return $twig;
            }),
            Guard::class => \DI\factory(function (ResponseFactoryInterface $responseFactory, Twig $twig): Guard {
                $guard = new Guard($responseFactory);
                $guard->setPersistentTokenMode(true);
                $guard->setFailureHandler(
                    fn (ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface =>
                        $twig->render($responseFactory->createResponse(400), 'error.twig', [
                            'title' => 'That form has expired',
                            'error_code' => 400,
                        ])
                );

                return $guard;
            }),
            RequestResetMiddleware::class => \DI\autowire()
                ->constructorParameter('globalDefaults', ['is_admin' => false]),
        ]);

        $app = Bridge::create($container);

        // Last added runs first: (ContentSecurityPolicy) -> Error -> (recorder) -> RequestReset -> Guard -> Csrf
        // -> Twig -> route.
        $app->add(TwigMiddleware::create($app, $container->get(Twig::class)));
        $app->add(CsrfMiddleware::class);
        $app->add(Guard::class);
        if ($requestReset) {
            $app->add(RequestResetMiddleware::class);
        }
        // ErrorMiddleware turns any exception into a 500 page; keep the exception for lastError().
        $app->add(
            function (
                ServerRequestInterface $request,
                RequestHandlerInterface $handler
            ) use ($container): ResponseInterface {
                $container->set(self::LAST_THROWABLE, null);
                try {
                    return $handler->handle($request);
                } catch (Throwable $e) {
                    $container->set(self::LAST_THROWABLE, $e);

                    throw $e;
                }
            }
        );
        if ($cspBeforeError) {
            $app->add(ContentSecurityPolicyMiddleware::class);
        }
        $app->add(ErrorMiddleware::class);
        if ($csp) {
            $app->add(ContentSecurityPolicyMiddleware::class);
        }

        $app->get('/health', function (ResponseInterface $response): ResponseInterface {
            $response->getBody()->write('ok');

            return $response;
        });
        $app->get('/form', fn (ResponseInterface $response, Twig $twig): ResponseInterface =>
            $twig->render($response, 'form.twig'));
        $app->get('/admin', function (ResponseInterface $response, Twig $twig): ResponseInterface {
            $twig->getEnvironment()->addGlobal('is_admin', true);

            return $twig->render($response, 'form.twig');
        });
        $app->get('/script', fn (ResponseInterface $response, Twig $twig): ResponseInterface =>
            $twig->render($response, 'script.twig'));
        $app->get('/boom', fn (): never => throw new RuntimeException('The controller failed.'));
        $app->get('/boom-middleware', fn (ResponseInterface $response): ResponseInterface => $response)
            ->add(fn (): never => throw new RuntimeException('A middleware inside the stack failed.'));
        $app->get('/own-policy', fn (ResponseInterface $response): ResponseInterface =>
            $response->withHeader('Content-Security-Policy', "default-src 'none'"));
        $app->post('/submit', function (ResponseInterface $response): ResponseInterface {
            $response->getBody()->write('saved');

            return $response;
        });
        $app->post(
            '/login',
            function (ResponseInterface $response, AuthService $auth, MeekroDB $db): ResponseInterface {
                $user = TestDataFactory::createUser($db);
                $auth->login($user);
                $response->getBody()->write((string) $user->id);

                return $response;
            }
        );
        $app->get('/whoami', function (ResponseInterface $response, AuthService $auth): ResponseInterface {
            $user = $auth->getUser();
            $response->getBody()->write($user instanceof User ? (string) $user->id : 'anonymous');

            return $response;
        });

        return $app;
    }

    /**
     * What a worker loop does to keep one request's globals from the next when RequestResetMiddleware does not.
     *
     * @param App<covariant ContainerInterface|null> $app
     */
    public static function emptyTwigGlobals(App $app): void
    {
        $globals = new ReflectionProperty(Environment::class, 'globals');
        $globals->setValue($app->getContainer()?->get(Twig::class)->getEnvironment(), []);
    }

    /**
     * Describes the exception behind the app's latest response, for use as an assertion message:
     * the error page itself says nothing about what went wrong.
     *
     * @param App<Container> $app
     */
    public static function lastError(App $app): string
    {
        $container = $app->getContainer();
        $e = $container?->has(self::LAST_THROWABLE) === true ? $container->get(self::LAST_THROWABLE) : null;
        if (!$e instanceof Throwable) {
            return 'The fixture app handled its latest request without an exception.';
        }

        return sprintf(
            'The fixture app threw %s: %s (%s:%d)',
            $e::class,
            $e->getMessage(),
            $e->getFile(),
            $e->getLine()
        );
    }

    /**
     * Reads the CSRF hidden fields out of a rendered form.
     *
     * @return array<string, string> Field name => value; values are empty strings when the form has none.
     */
    public static function csrfFields(ResponseInterface $response): array
    {
        $fields = [];
        preg_match_all(
            '/<input type="hidden" name="([^"]*)" value="([^"]*)">/',
            (string) $response->getBody(),
            $matches,
            PREG_SET_ORDER
        );
        foreach ($matches as $match) {
            $fields[html_entity_decode($match[1])] = html_entity_decode($match[2]);
        }

        return $fields;
    }
}
