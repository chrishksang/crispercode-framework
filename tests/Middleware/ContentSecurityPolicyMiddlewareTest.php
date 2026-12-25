<?php

declare(strict_types=1);

namespace Tests\CrisperCode\Middleware;

use Closure;
use CrisperCode\Middleware\ContentSecurityPolicyMiddleware;
use CrisperCode\Middleware\ErrorMiddleware;
use CrisperCode\Security\ContentSecurityPolicy;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Slim\Views\Twig;
use Twig\Loader\ArrayLoader;

class ContentSecurityPolicyMiddlewareTest extends TestCase
{
    private const string ENFORCE = 'Content-Security-Policy';
    private const string REPORT_ONLY = 'Content-Security-Policy-Report-Only';

    private Twig $twig;

    protected function setUp(): void
    {
        $this->twig = new Twig(new ArrayLoader([
            'page.twig' => '<script nonce="{{ csp_nonce }}"></script>',
        ]));
    }

    public function testSetsTheDefaultPolicyWithTheNonceInScriptSrc(): void
    {
        $response = $this->send(new ContentSecurityPolicyMiddleware($this->twig));

        $nonce = $this->nonce($response);
        self::assertSame(
            "default-src 'self'; script-src 'self' 'nonce-" . $nonce . "'; style-src 'self' 'unsafe-inline';"
            . " img-src 'self' data:; connect-src 'self'; font-src 'self'; object-src 'none'; base-uri 'none';"
            . " form-action 'self'; frame-ancestors 'none'",
            $response->getHeaderLine(self::ENFORCE)
        );
        self::assertFalse($response->hasHeader(self::REPORT_ONLY));
    }

    public function testNonceIsAtLeast128BitsOfBase64(): void
    {
        $nonce = $this->nonce($this->send(new ContentSecurityPolicyMiddleware($this->twig)));

        $bytes = base64_decode($nonce, true);
        self::assertNotFalse($bytes);
        self::assertGreaterThanOrEqual(16, strlen($bytes));
    }

    public function testNonceIsNewForEveryRequestThroughOneInstance(): void
    {
        $middleware = new ContentSecurityPolicyMiddleware($this->twig);

        $nonces = [];
        for ($i = 0; $i < 5; $i++) {
            $nonces[] = $this->nonce($this->send($middleware));
        }

        self::assertCount(5, array_unique($nonces));
    }

    public function testTemplateAndRequestAttributeCarryTheNonceOfTheHeader(): void
    {
        $seen = null;
        $response = $this->send(
            new ContentSecurityPolicyMiddleware($this->twig),
            function (ServerRequestInterface $request) use (&$seen): ResponseInterface {
                $seen = $request->getAttribute(ContentSecurityPolicyMiddleware::REQUEST_ATTRIBUTE);

                return $this->twig->render(new Response(), 'page.twig');
            }
        );

        $nonce = $this->nonce($response);
        self::assertSame($nonce, $seen);
        self::assertSame('<script nonce="' . $nonce . '"></script>', (string) $response->getBody());
    }

    public function testTwigGlobalIsEmptyAgainOnceTheRequestIsHandled(): void
    {
        $this->send(new ContentSecurityPolicyMiddleware($this->twig));

        self::assertSame('', $this->twig->getEnvironment()->getGlobals()['csp_nonce'] ?? null);
        self::assertSame('<script nonce=""></script>', $this->twig->fetch('page.twig'));
    }

    public function testTwigGlobalIsEmptyAgainWhenTheHandlerThrows(): void
    {
        $middleware = new ContentSecurityPolicyMiddleware($this->twig);

        try {
            $this->send($middleware, static fn (): never => throw new RuntimeException('boom'));
            self::fail('The exception was swallowed.');
        } catch (RuntimeException $e) {
            self::assertSame('boom', $e->getMessage());
        }

        self::assertSame('', $this->twig->getEnvironment()->getGlobals()['csp_nonce'] ?? null);
    }

    public function testReportOnlyModeUsesOnlyTheReportOnlyHeader(): void
    {
        $response = $this->send(new ContentSecurityPolicyMiddleware($this->twig, reportOnly: true));

        self::assertFalse($response->hasHeader(self::ENFORCE));
        self::assertStringContainsString(
            "script-src 'self' 'nonce-" . $this->nonce($response) . "';",
            $response->getHeaderLine(self::REPORT_ONLY)
        );
    }

    public function testAppPolicyReplacesAddsRemovesAndReports(): void
    {
        $policy = ContentSecurityPolicy::defaults()
            ->with('font-src', "'self'", 'https://fonts.example.com')
            ->withAdded('img-src', 'https:')
            ->withAdded('connect-src', 'https://mercure.example.com')
            ->without('form-action')
            ->with('report-uri', '/csp-report')
            ->with('report-to', 'csp');

        $response = $this->send(new ContentSecurityPolicyMiddleware($this->twig, $policy));

        self::assertSame(
            "default-src 'self'; script-src 'self' 'nonce-" . $this->nonce($response) . "';"
            . " style-src 'self' 'unsafe-inline'; img-src 'self' data: https:;"
            . " connect-src 'self' https://mercure.example.com; font-src 'self' https://fonts.example.com;"
            . " object-src 'none'; base-uri 'none'; frame-ancestors 'none'; report-uri /csp-report; report-to csp",
            $response->getHeaderLine(self::ENFORCE)
        );
    }

    public function testStyleSrcGetsNoNonceUnlessAskedFor(): void
    {
        $response = $this->send(new ContentSecurityPolicyMiddleware($this->twig));

        self::assertStringContainsString("style-src 'self' 'unsafe-inline';", $response->getHeaderLine(self::ENFORCE));
    }

    public function testStyleSrcGetsTheNonceWhenAskedFor(): void
    {
        $response = $this->send(new ContentSecurityPolicyMiddleware($this->twig, nonceStyles: true));

        $nonce = $this->nonce($response);
        self::assertStringContainsString(
            "style-src 'self' 'unsafe-inline' 'nonce-" . $nonce . "';",
            $response->getHeaderLine(self::ENFORCE)
        );
        self::assertStringContainsString("script-src 'self' 'nonce-" . $nonce . "';", $response->getHeaderLine(self::ENFORCE));
    }

    public function testElementDirectivesGetTheNonceToo(): void
    {
        $policy = ContentSecurityPolicy::defaults()
            ->with('script-src-elem', "'self'")
            ->with('script-src-attr', "'none'")
            ->with('style-src-elem', "'self'");

        $header = $this->send(new ContentSecurityPolicyMiddleware($this->twig, $policy, nonceStyles: true))
            ->getHeaderLine(self::ENFORCE);

        self::assertMatchesRegularExpression("/script-src-elem 'self' 'nonce-[^']+';/", $header);
        self::assertMatchesRegularExpression("/style-src-elem 'self' 'nonce-[^']+'/", $header);
        self::assertStringContainsString("script-src-attr 'none';", $header);
    }

    public function testPolicyWithoutScriptSrcIsSentWithoutANonce(): void
    {
        $policy = ContentSecurityPolicy::defaults()->without('script-src');

        $header = $this->send(new ContentSecurityPolicyMiddleware($this->twig, $policy))->getHeaderLine(self::ENFORCE);

        self::assertStringNotContainsString('nonce-', $header);
        self::assertStringNotContainsString('script-src', $header);
    }

    public function testPolicyWithANonceOfItsOwnIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('nonce');

        new ContentSecurityPolicyMiddleware(
            $this->twig,
            ContentSecurityPolicy::defaults()->withAdded('script-src', "'nonce-c3RhdGlj'")
        );
    }

    public function testEmptyPolicyIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ContentSecurityPolicyMiddleware($this->twig, new ContentSecurityPolicy());
    }

    public function testKeepsThePolicyAControllerSetOnItsResponse(): void
    {
        $own = "default-src 'none'; sandbox";

        $response = $this->send(
            new ContentSecurityPolicyMiddleware($this->twig),
            static fn (): ResponseInterface => (new Response())->withHeader(self::ENFORCE, $own)
        );

        self::assertSame([$own], $response->getHeader(self::ENFORCE));
    }

    public function testControllerHeaderOfTheOtherKindDoesNotReplaceTheMiddlewares(): void
    {
        $own = "default-src 'none'";

        $response = $this->send(
            new ContentSecurityPolicyMiddleware($this->twig),
            static fn (): ResponseInterface => (new Response())->withHeader(self::REPORT_ONLY, $own)
        );

        self::assertSame([$own], $response->getHeader(self::REPORT_ONLY));
        self::assertStringStartsWith("default-src 'self';", $response->getHeaderLine(self::ENFORCE));

        $response = $this->send(
            new ContentSecurityPolicyMiddleware($this->twig, reportOnly: true),
            static fn (): ResponseInterface => (new Response())->withHeader(self::ENFORCE, $own)
        );

        self::assertSame([$own], $response->getHeader(self::ENFORCE));
        self::assertStringStartsWith("default-src 'self';", $response->getHeaderLine(self::REPORT_ONLY));
    }

    public function testRequestHandledInsideAnotherLeavesTheOuterRequestItsNonce(): void
    {
        $middleware = new ContentSecurityPolicyMiddleware($this->twig);
        $inner = null;

        $outer = $this->send($middleware, function () use ($middleware, &$inner): ResponseInterface {
            $inner = $this->send(
                $middleware,
                fn (): ResponseInterface => $this->twig->render(new Response(), 'page.twig')
            );

            return $this->twig->render(new Response(), 'page.twig');
        });

        self::assertInstanceOf(ResponseInterface::class, $inner);
        self::assertSame('<script nonce="' . $this->nonce($inner) . '"></script>', (string) $inner->getBody());
        self::assertSame('<script nonce="' . $this->nonce($outer) . '"></script>', (string) $outer->getBody());
        self::assertNotSame($this->nonce($inner), $this->nonce($outer));
        self::assertSame('', $this->twig->getEnvironment()->getGlobals()['csp_nonce'] ?? null);
    }

    public function testNotModifiedResponseGetsNoPolicy(): void
    {
        foreach ([false, true] as $reportOnly) {
            $response = $this->send(
                new ContentSecurityPolicyMiddleware($this->twig, reportOnly: $reportOnly),
                static fn (): ResponseInterface => new Response(304)
            );

            self::assertFalse($response->hasHeader(self::ENFORCE));
            self::assertFalse($response->hasHeader(self::REPORT_ONLY));
        }
    }

    public function testEmptyHeaderOnTheResponseDoesNotSuppressThePolicy(): void
    {
        foreach ([self::ENFORCE => false, self::REPORT_ONLY => true] as $header => $reportOnly) {
            foreach (['', '  ', "\t"] as $empty) {
                $response = $this->send(
                    new ContentSecurityPolicyMiddleware($this->twig, reportOnly: $reportOnly),
                    static fn (): ResponseInterface => (new Response())->withHeader($header, $empty)
                );

                self::assertCount(1, $response->getHeader($header));
                self::assertStringStartsWith("default-src 'self'; script-src 'self' 'nonce-", $response->getHeaderLine($header));
            }
        }
    }

    public function testScriptSrcNoneIsSentAsWritten(): void
    {
        $policy = ContentSecurityPolicy::defaults()->with('script-src', "'NONE'")->with('script-src-elem', "'none'");

        $header = $this->send(new ContentSecurityPolicyMiddleware($this->twig, $policy))->getHeaderLine(self::ENFORCE);

        self::assertStringContainsString("script-src 'NONE';", $header);
        self::assertStringEndsWith("; script-src-elem 'none'", $header);
        self::assertStringNotContainsString('nonce-', $header);
    }

    public function testStyleSrcNoneIsSentAsWrittenWhenStylesGetTheNonce(): void
    {
        $policy = ContentSecurityPolicy::defaults()->with('style-src', "'none'");

        $header = $this->send(new ContentSecurityPolicyMiddleware($this->twig, $policy, nonceStyles: true))
            ->getHeaderLine(self::ENFORCE);

        self::assertStringContainsString("style-src 'none';", $header);
        self::assertSame(1, substr_count($header, 'nonce-'));
    }

    public function testADirectiveWithNoSourcesGetsNoNonce(): void
    {
        $policy = new ContentSecurityPolicy([
            'script-src' => [],
            'script-src-elem' => [],
            'style-src' => [],
            'style-src-elem' => [],
        ]);

        $header = $this->send(new ContentSecurityPolicyMiddleware($this->twig, $policy, nonceStyles: true))
            ->getHeaderLine(self::ENFORCE);

        self::assertSame('script-src; script-src-elem; style-src; style-src-elem', $header);
    }

    public function testViewThatRenderedBeforeTheGlobalWasRegisteredIsReported(): void
    {
        $this->twig->fetch('page.twig');
        $middleware = new ContentSecurityPolicyMiddleware($this->twig);

        try {
            $this->send($middleware);
            self::fail('A page would have been rendered without its nonce.');
        } catch (LogicException $e) {
            self::assertStringContainsString('"csp_nonce"', $e->getMessage());
            self::assertStringContainsString('TwigFactory', $e->getMessage());
            self::assertInstanceOf(LogicException::class, $e->getPrevious());
        }
    }

    public function testARequestHandledInsideAnotherIsNotTakenForAWrongOrder(): void
    {
        $middleware = new ContentSecurityPolicyMiddleware($this->twig);

        $response = $this->send($middleware, function (ServerRequestInterface $request) use ($middleware) {
            $handler = $this->createStub(RequestHandlerInterface::class);
            $handler->method('handle')->willReturn(new Response());

            return $middleware->process($request->withAttribute(ErrorMiddleware::REQUEST_ATTRIBUTE, true), $handler);
        });

        self::assertTrue($response->hasHeader(self::ENFORCE));
    }

    /**
     * @param (Closure(ServerRequestInterface): ResponseInterface)|null $next
     */
    private function send(ContentSecurityPolicyMiddleware $middleware, ?Closure $next = null): ResponseInterface
    {
        $next ??= static fn (): ResponseInterface => new Response();

        $handler = $this->createStub(RequestHandlerInterface::class);
        $handler->method('handle')->willReturnCallback($next);

        return $middleware->process((new ServerRequestFactory())->createServerRequest('GET', '/'), $handler);
    }

    private function nonce(ResponseInterface $response): string
    {
        $header = $response->getHeaderLine(self::ENFORCE) . $response->getHeaderLine(self::REPORT_ONLY);
        self::assertSame(1, preg_match("/script-src [^;]*'nonce-([^']+)'/", $header, $match), $header);

        return $match[1];
    }
}
