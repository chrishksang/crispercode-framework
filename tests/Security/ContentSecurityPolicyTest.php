<?php

declare(strict_types=1);

namespace Tests\CrisperCode\Security;

use CrisperCode\Security\ContentSecurityPolicy;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ContentSecurityPolicyTest extends TestCase
{
    private const string DEFAULTS = "default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline';"
        . " img-src 'self' data:; connect-src 'self'; font-src 'self'; object-src 'none'; base-uri 'none';"
        . " form-action 'self'; frame-ancestors 'none'";

    public function testDefaults(): void
    {
        self::assertSame(self::DEFAULTS, ContentSecurityPolicy::defaults()->headerValue());
    }

    public function testBuiltFromAnArrayOfDirectives(): void
    {
        $policy = new ContentSecurityPolicy([
            'default-src' => ["'none'"],
            'img-src' => ["'self'", 'https://img.example.com'],
            'upgrade-insecure-requests' => [],
        ]);

        self::assertSame(
            "default-src 'none'; img-src 'self' https://img.example.com; upgrade-insecure-requests",
            $policy->headerValue()
        );
        self::assertSame(["'self'", 'https://img.example.com'], $policy->sources('img-src'));
        self::assertTrue($policy->has('img-src'));
        self::assertFalse($policy->has('script-src'));
        self::assertSame([], $policy->sources('script-src'));
    }

    public function testWithReplacesADirective(): void
    {
        $policy = ContentSecurityPolicy::defaults()->with('img-src', "'self'", 'https:');

        self::assertSame(["'self'", 'https:'], $policy->sources('img-src'));
    }

    public function testWithAddsADirectiveThePolicyDidNotHave(): void
    {
        $policy = ContentSecurityPolicy::defaults()
            ->with('report-uri', '/csp-report')
            ->with('report-to', 'csp');

        self::assertStringEndsWith(
            "frame-ancestors 'none'; report-uri /csp-report; report-to csp",
            $policy->headerValue()
        );
    }

    public function testWithAddedAppendsSources(): void
    {
        $policy = ContentSecurityPolicy::defaults()
            ->withAdded('img-src', 'https:')
            ->withAdded('connect-src', 'https://mercure.example.com', "'self'");

        self::assertSame(["'self'", 'data:', 'https:'], $policy->sources('img-src'));
        self::assertSame(["'self'", 'https://mercure.example.com'], $policy->sources('connect-src'));
    }

    public function testWithAddedTakesTheDirectiveOutOfNone(): void
    {
        $policy = ContentSecurityPolicy::defaults()->withAdded('object-src', "'self'");

        self::assertSame(["'self'"], $policy->sources('object-src'));
    }

    public function testWithAddedRefusesADirectiveThePolicyDoesNotHave(): void
    {
        // It would stop falling back to default-src and allow only what was added.
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('media-src');

        ContentSecurityPolicy::defaults()->withAdded('media-src', 'https:');
    }

    public function testWithoutRemovesADirective(): void
    {
        $policy = ContentSecurityPolicy::defaults()->without('font-src');

        self::assertFalse($policy->has('font-src'));
        self::assertStringNotContainsString('font-src', $policy->headerValue());
    }

    public function testIsImmutable(): void
    {
        $policy = ContentSecurityPolicy::defaults();

        $policy->with('img-src', 'https:');
        $policy->withAdded('img-src', 'https:');
        $policy->without('img-src');

        self::assertSame(self::DEFAULTS, $policy->headerValue());
    }

    public function testDirectiveNamesAreLowerCased(): void
    {
        $policy = (new ContentSecurityPolicy(['IMG-SRC' => ["'self'"]]))->withAdded('Img-Src', 'data:');

        self::assertSame("img-src 'self' data:", $policy->headerValue());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function badSources(): array
    {
        return [
            'second directive' => ["https://a.example; script-src 'unsafe-inline'"],
            'semicolon' => ['https://a.example;'],
            'second policy' => ["https://a.example, script-src 'unsafe-inline'"],
            'comma' => ['a,b'],
            'newline' => ["https://a.example\nX-Injected: 1"],
            'carriage return' => ["https://a.example\r\nSet-Cookie: a=b"],
            'two sources in one' => ["'self' https:"],
            'tab' => ["'self'\thttps:"],
            'nul' => ["https://a.example\0"],
            'not ascii' => ['https://exämple.com'],
            'empty' => [''],
        ];
    }

    #[DataProvider('badSources')]
    public function testSourceThatWouldBreakOutOfItsDirectiveIsRefused(string $source): void
    {
        foreach (
            [
                static fn (): ContentSecurityPolicy => new ContentSecurityPolicy(['img-src' => [$source]]),
                static fn (): ContentSecurityPolicy => ContentSecurityPolicy::defaults()->with('img-src', $source),
                static fn (): ContentSecurityPolicy => ContentSecurityPolicy::defaults()->withAdded('img-src', $source),
                static fn (): ContentSecurityPolicy => ContentSecurityPolicy::defaults()->with('report-uri', $source),
            ] as $build
        ) {
            try {
                $build();
                self::fail('Accepted the source ' . json_encode($source));
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function badDirectives(): array
    {
        return [
            'with a value' => ["script-src 'unsafe-inline'; img-src"],
            'semicolon' => ['img-src;'],
            'comma' => ['img-src,'],
            'newline' => ["img-src\n"],
            'space' => ['img src'],
            'underscore' => ['img_src'],
            'empty' => [''],
        ];
    }

    #[DataProvider('badDirectives')]
    public function testDirectiveNameThatIsNotOneIsRefused(string $directive): void
    {
        foreach (
            [
                static fn (): ContentSecurityPolicy => new ContentSecurityPolicy([$directive => ["'self'"]]),
                static fn (): ContentSecurityPolicy => ContentSecurityPolicy::defaults()->with($directive, "'self'"),
                static fn (): ContentSecurityPolicy => ContentSecurityPolicy::defaults()->withAdded($directive, "'self'"),
                static fn (): ContentSecurityPolicy => ContentSecurityPolicy::defaults()->without($directive),
            ] as $build
        ) {
            try {
                $build();
                self::fail('Accepted the directive ' . json_encode($directive));
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testDirectivesMustBeKeyedByName(): void
    {
        $this->expectException(InvalidArgumentException::class);

        // @phpstan-ignore argument.type
        new ContentSecurityPolicy([["'self'"]]);
    }

    public function testSourcesMustBeAListOfStrings(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('img-src');

        // @phpstan-ignore argument.type
        new ContentSecurityPolicy(['img-src' => "'self' data:"]);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unquotedKeywords(): array
    {
        return [
            'self' => ['self'],
            'none' => ['none'],
            'unsafe-inline' => ['unsafe-inline'],
            'unsafe-eval' => ['Unsafe-Eval'],
            'strict-dynamic' => ['strict-dynamic'],
            'nonce' => ['nonce-abc'],
            'hash' => ['sha256-abc='],
        ];
    }

    #[DataProvider('unquotedKeywords')]
    public function testKeywordWithoutItsQuotesIsRefused(string $source): void
    {
        // A browser reads it as a host name, so the directive would not mean what was written.
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("'" . $source . "'");

        ContentSecurityPolicy::defaults()->withAdded('script-src', $source);
    }

    public function testWordsThatAreKeywordsElsewhereAreValuesInOtherDirectives(): void
    {
        $policy = ContentSecurityPolicy::defaults()->with('report-to', 'self')->with('sandbox', 'allow-scripts');

        self::assertStringEndsWith('report-to self; sandbox allow-scripts', $policy->headerValue());
    }

    public function testNoneCannotBeCombinedWithOtherSources(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("'none'");

        ContentSecurityPolicy::defaults()->with('object-src', "'none'", "'self'");
    }

    public function testNoneInAnyCaseCannotBeCombinedWithOtherSources(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("'none'");

        ContentSecurityPolicy::defaults()->with('object-src', "'NONE'", "'self'");
    }

    public function testWithAddedTakesTheDirectiveOutOfNoneInAnyCase(): void
    {
        $policy = ContentSecurityPolicy::defaults()->with('object-src', "'None'")->withAdded('object-src', "'self'");

        self::assertSame(["'self'"], $policy->sources('object-src'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function hostsThatLookLikeKeywords(): array
    {
        return [
            'sha256 host' => ['sha256-cdn.example.com'],
            'sha512 host with a port' => ['sha512-assets.example.com:8443'],
            'nonce host' => ['nonce-host.example'],
            'nonce host with a scheme' => ['https://nonce-abc'],
        ];
    }

    #[DataProvider('hostsThatLookLikeKeywords')]
    public function testHostWhoseNameStartsLikeANonceOrHashIsAccepted(string $host): void
    {
        $policy = ContentSecurityPolicy::defaults()->withAdded('script-src', $host);

        self::assertSame(["'self'", $host], $policy->sources('script-src'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unquotedNoncesAndHashes(): array
    {
        return [
            'nonce' => ['nonce-c3RhdGlj'],
            'padded nonce' => ['nonce-YWJjZA=='],
            'base64 hash' => ['sha256-B2yPHKaXnvFWtRChIbabYmUBFZdVfKKXHbWtWidDVF8='],
            'base64url hash' => ['SHA384-oqVuAfXRKap7fdgcCY5uykM6-R9GqQ8K_uxy9rx7HNQlGYl1kPzQho1wx4JwY8wC'],
            'hash with a slash and a plus' => ['sha512-a/b+c='],
        ];
    }

    #[DataProvider('unquotedNoncesAndHashes')]
    public function testNonceOrHashWithoutItsQuotesIsRefused(string $source): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("'" . $source . "'");

        ContentSecurityPolicy::defaults()->withAdded('script-src', $source);
    }
}
