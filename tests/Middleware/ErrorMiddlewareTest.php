<?php

declare(strict_types=1);

namespace Tests\CrisperCode\Middleware;

use CrisperCode\Config\FrameworkConfig;
use CrisperCode\Middleware\ErrorMiddleware;
use Monolog\Formatter\JsonFormatter;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use Slim\Exception\HttpMethodNotAllowedException;
use Slim\Exception\HttpNotFoundException;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Views\Twig;
use Throwable;

class ErrorMiddlewareTest extends TestCase
{
    // Random, so that the checkout path in a logged file or trace does not contain them.
    private const HOST = 'leak-check-4d81.example.test';
    private const QUERY_SECRET = 'q9Zx3kV7pLm2';
    private const REFERER_SECRET = 'Rf8wN4tYc6Jd';

    public function testPassesAResponseThroughUntouched(): void
    {
        $response = (new ResponseFactory())->createResponse(204);
        $handler = $this->createStub(RequestHandlerInterface::class);
        $handler->method('handle')->willReturn($response);

        $this->assertSame($response, $this->middleware()->process($this->request('GET', '/'), $handler));
    }

    public function testNotFoundRendersTheNotFoundPage(): void
    {
        $request = $this->request('GET', '/missing');

        $response = $this->handle($request, new HttpNotFoundException($request));

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('rendered 404.twig 404', (string) $response->getBody());
    }

    public function testNotFoundUnderAJsonPathPrefixIsJson(): void
    {
        $request = $this->request('GET', '/api/missing');

        $response = $this->handle($request, new HttpNotFoundException($request), jsonPathPrefixes: ['/api/']);

        $this->assertJsonError(404, 'Not found', $response);
    }

    public function testAPathThatOnlyResemblesAJsonPrefixGetsThePage(): void
    {
        $request = $this->request('GET', '/apiary');

        $response = $this->handle($request, new HttpNotFoundException($request), jsonPathPrefixes: ['/api/']);

        $this->assertSame('rendered 404.twig 404', (string) $response->getBody());
    }

    public function testNotFoundForAClientThatAsksForJsonIsJson(): void
    {
        $request = $this->request('GET', '/missing')->withHeader('Accept', 'application/json');

        $this->assertJsonError(404, 'Not found', $this->handle($request, new HttpNotFoundException($request)));
    }

    public function testABrowserThatAlsoAcceptsJsonGetsThePage(): void
    {
        $request = $this->request('GET', '/missing')
            ->withHeader('Accept', 'text/html,application/xhtml+xml,application/json;q=0.9,*/*;q=0.8');

        $response = $this->handle($request, new HttpNotFoundException($request));

        $this->assertSame('rendered 404.twig 404', (string) $response->getBody());
    }

    public function testMethodNotAllowedIsA405ThatNamesTheAllowedMethods(): void
    {
        $request = $this->request('DELETE', '/notes');
        $exception = (new HttpMethodNotAllowedException($request))->setAllowedMethods(['GET', 'POST']);

        $response = $this->handle($request, $exception);

        $this->assertSame(405, $response->getStatusCode());
        $this->assertSame('GET, POST', $response->getHeaderLine('Allow'));
        $this->assertSame('rendered error.twig 405', (string) $response->getBody());
    }

    public function testMethodNotAllowedIsNotRethrownInDevelopment(): void
    {
        $request = $this->request('DELETE', '/notes');
        $exception = (new HttpMethodNotAllowedException($request))->setAllowedMethods(['GET']);

        $response = $this->handle($request, $exception, environment: 'development');

        $this->assertSame(405, $response->getStatusCode());
    }

    public function testMethodNotAllowedUnderAJsonPathPrefixIsJson(): void
    {
        $request = $this->request('DELETE', '/api/notes');
        $exception = (new HttpMethodNotAllowedException($request))->setAllowedMethods(['GET']);

        $response = $this->handle($request, $exception, jsonPathPrefixes: ['/api/']);

        $this->assertJsonError(405, 'Method not allowed', $response);
        $this->assertSame('GET', $response->getHeaderLine('Allow'));
    }

    public function testAnythingElseRendersTheErrorPageInProduction(): void
    {
        $response = $this->handle($this->request('GET', '/'), new RuntimeException('database password is hunter2'));

        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame('rendered error.twig 500', (string) $response->getBody());
    }

    public function testAnythingElseUnderAJsonPathPrefixIsJsonThatHidesTheCause(): void
    {
        $response = $this->handle(
            $this->request('GET', '/api/notes'),
            new RuntimeException('database password is hunter2'),
            jsonPathPrefixes: ['/api/']
        );

        $this->assertJsonError(500, 'Internal server error', $response);
        $this->assertStringNotContainsString('hunter2', (string) $response->getBody());
    }

    public function testAnythingElseIsRethrownInDevelopment(): void
    {
        $exception = new RuntimeException('boom');

        try {
            $this->handle($this->request('GET', '/api/notes'), $exception, 'development', ['/api/']);
            $this->fail('Expected the exception to be rethrown.');
        } catch (RuntimeException $caught) {
            $this->assertSame($exception, $caught);
        }
    }

    public function testFallsBackToPlainHtmlWhenTheErrorPageCannotBeRendered(): void
    {
        $view = $this->createStub(Twig::class);
        $view->method('render')->willThrowException(new RuntimeException('template missing'));

        $response = $this->handle($this->request('GET', '/'), new RuntimeException('boom'), view: $view);

        $this->assertSame(500, $response->getStatusCode());
        $this->assertStringContainsString('Oops! Something went wrong', (string) $response->getBody());
        $this->assertStringContainsString('<style>', (string) $response->getBody());
    }

    public function testPlainHtmlFallbackGivesItsStyleTheNonceOfTheRequest(): void
    {
        $view = $this->createStub(Twig::class);
        $view->method('render')->willThrowException(new RuntimeException('template missing'));
        $request = $this->request('GET', '/')->withAttribute('csp_nonce', 'bm9uY2U+"');

        $response = $this->handle($request, new RuntimeException('boom'), view: $view);

        $this->assertStringContainsString('<style nonce="bm9uY2U+&quot;">', (string) $response->getBody());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function loggedCases(): iterable
    {
        foreach (['production', 'development'] as $environment) {
            foreach (['not found', 'method not allowed', 'server fault'] as $case) {
                yield $case . ' in ' . $environment => [$case, $environment];
            }
        }
    }

    #[DataProvider('loggedCases')]
    public function testNoLogRecordCarriesTheQueryStringOrTheHost(string $case, string $environment): void
    {
        $records = $this->recordsFor($case, $environment);

        $this->assertCount(1, $records);

        // The whole record, so that a field added later is searched too.
        $formatter = new JsonFormatter();
        $formatter->includeStacktraces();
        $written = $formatter->format($records[0]);

        $this->assertStringNotContainsString(self::QUERY_SECRET, $written);
        $this->assertStringNotContainsString(self::REFERER_SECRET, $written);
        $this->assertStringNotContainsString(self::HOST, $written);

        $this->assertSame('/a/b', $records[0]->context['path']);
        $this->assertSame('PUT', $records[0]->context['method']);
    }

    #[DataProvider('loggedCases')]
    public function testAClientErrorIsANoticeWithoutATraceAndAServerFaultAnErrorWithOne(
        string $case,
        string $environment,
    ): void {
        $record = $this->recordsFor($case, $environment)[0];

        if ($case === 'server fault') {
            $this->assertSame(Level::Error, $record->level);
            $this->assertSame('Unhandled exception', $record->message);
            $this->assertSame(
                ['message', 'file', 'line', 'trace', 'path', 'method'],
                array_keys($record->context)
            );
            $this->assertSame('boom', $record->context['message']);

            return;
        }

        $this->assertSame(Level::Notice, $record->level);
        $this->assertSame($case === 'not found' ? 'Not found' : 'Method not allowed', $record->message);
        $this->assertSame(['status', 'file', 'line', 'path', 'method'], array_keys($record->context));
        $this->assertSame($case === 'not found' ? 404 : 405, $record->context['status']);
        $this->assertSame(__FILE__, $record->context['file']);
        $this->assertIsInt($record->context['line']);
    }

    /**
     * @return list<LogRecord>
     */
    private function recordsFor(string $case, string $environment): array
    {
        $request = $this->request('PUT', 'https://' . self::HOST . '/a/b?selector=' . self::QUERY_SECRET)
            ->withHeader('Referer', 'https://' . self::HOST . '/search?q=' . self::REFERER_SECRET);
        $exception = match ($case) {
            'not found' => new HttpNotFoundException($request),
            'method not allowed' => (new HttpMethodNotAllowedException($request))->setAllowedMethods(['GET']),
            default => new RuntimeException('boom'),
        };

        $handler = new TestHandler();

        try {
            $this->handle($request, $exception, $environment, logger: new Logger('test', [$handler]));
        } catch (RuntimeException) {
            // Development rethrows a server fault once it is logged.
        }

        return array_values($handler->getRecords());
    }

    /**
     * @param list<string> $jsonPathPrefixes
     */
    private function handle(
        ServerRequestInterface $request,
        Throwable $exception,
        string $environment = 'production',
        array $jsonPathPrefixes = [],
        ?Twig $view = null,
        LoggerInterface $logger = new NullLogger(),
    ): ResponseInterface {
        $handler = $this->createStub(RequestHandlerInterface::class);
        $handler->method('handle')->willThrowException($exception);

        return $this->middleware($environment, $jsonPathPrefixes, $view, $logger)->process($request, $handler);
    }

    /**
     * @param list<string> $jsonPathPrefixes
     */
    private function middleware(
        string $environment = 'production',
        array $jsonPathPrefixes = [],
        ?Twig $view = null,
        LoggerInterface $logger = new NullLogger(),
    ): ErrorMiddleware {
        if (!$view instanceof Twig) {
            // Stands in for the templates: writes which one was asked for, and with which code.
            $view = $this->createStub(Twig::class);
            $view->method('render')->willReturnCallback(
                static function (ResponseInterface $response, string $template, array $data): ResponseInterface {
                    $response->getBody()->write(sprintf('rendered %s %d', $template, $data['error_code']));

                    return $response;
                }
            );
        }

        return new ErrorMiddleware(
            new ResponseFactory(),
            $view,
            $logger,
            new FrameworkConfig(rootPath: sys_get_temp_dir(), environment: $environment, appName: 'Test'),
            $jsonPathPrefixes,
        );
    }

    private function request(string $method, string $path): ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest($method, $path);
    }

    private function assertJsonError(int $status, string $message, ResponseInterface $response): void
    {
        $this->assertSame($status, $response->getStatusCode());
        $this->assertSame('application/json', $response->getHeaderLine('Content-Type'));
        $this->assertSame(['error' => $message], json_decode((string) $response->getBody(), true));
    }
}
