<?php

declare(strict_types=1);

namespace CrisperCode\Security;

use InvalidArgumentException;

/**
 * A Content-Security-Policy as directives and their sources, for an app to
 * adjust without editing the header as a string. Immutable: every change
 * returns a new policy.
 *
 * Names and sources are checked when the policy is built, so that no value can
 * end its directive or the header and start another. Which directives exist is
 * not checked: a misspelt one is sent as written and browsers ignore it.
 *
 * ContentSecurityPolicyMiddleware adds the nonce of each request; a policy
 * given to it holds none.
 */
final readonly class ContentSecurityPolicy
{
    private const string NONE = "'none'";

    /** Directives without `-src` in their name whose value is a source list too. */
    private const array SOURCE_LISTS = ['base-uri', 'form-action', 'frame-ancestors'];

    private const string KEYWORD = '/^(self|none|unsafe-inline|unsafe-eval|unsafe-hashes|wasm-unsafe-eval'
        . '|strict-dynamic|report-sample|inline-speculation-rules'
        // Base64 only after the prefix: sha256-cdn.example.com is a host.
        . '|(nonce|sha256|sha384|sha512)-[a-z0-9+\/_-]+={0,2})$/Di';

    /** @var array<string, list<string>> */
    private array $directives;

    /**
     * @param array<string, list<string>> $directives Directive => sources, in the order they are sent. A
     *        source is one entry, with its quotes when it is a keyword: ["'self'", 'data:'].
     *
     * @throws InvalidArgumentException If a name is not a directive name, or a source is empty or has a
     *         character that cannot be part of one: whitespace, `;`, `,`, a control or non-ASCII character.
     */
    public function __construct(array $directives = [])
    {
        $checked = [];
        foreach ($directives as $name => $sources) {
            $name = self::directive((string) $name);
            if (!is_array($sources)) {
                throw new InvalidArgumentException(sprintf(
                    'The sources of the Content-Security-Policy directive "%s" must be a list with one source'
                    . ' per entry, e.g. ["\'self\'", "data:"].',
                    $name
                ));
            }
            $checked[$name] = self::sourceList($name, $sources);
        }

        $this->directives = $checked;
    }

    /**
     * Same-origin content only, no plugins, no framing and no `<base>`. Inline styles are allowed; inline
     * scripts are not, and run only with the nonce the middleware adds to `script-src`.
     */
    public static function defaults(): self
    {
        return new self([
            'default-src' => ["'self'"],
            'script-src' => ["'self'"],
            'style-src' => ["'self'", "'unsafe-inline'"],
            'img-src' => ["'self'", 'data:'],
            'connect-src' => ["'self'"],
            'font-src' => ["'self'"],
            'object-src' => [self::NONE],
            'base-uri' => [self::NONE],
            'form-action' => ["'self'"],
            'frame-ancestors' => [self::NONE],
        ]);
    }

    /**
     * Sets a directive, replacing its sources if the policy has it. With no sources it is sent as the name
     * alone, as `upgrade-insecure-requests` is.
     *
     * @throws InvalidArgumentException As the constructor.
     */
    public function with(string $directive, string ...$sources): self
    {
        $directives = $this->directives;
        $directives[self::directive($directive)] = array_values($sources);

        return new self($directives);
    }

    /**
     * Adds sources to a directive the policy has. One that was `'none'` allows only what is added.
     *
     * @throws InvalidArgumentException As the constructor, and if the policy does not have the directive:
     *         creating it would end its fall back to `default-src` and allow only what was added.
     */
    public function withAdded(string $directive, string ...$sources): self
    {
        $directive = self::directive($directive);
        if (!isset($this->directives[$directive])) {
            throw new InvalidArgumentException(sprintf(
                'The Content-Security-Policy has no "%s" directive to add sources to. Set it whole, with'
                . ' with(): a directive that is added no longer falls back to default-src.',
                $directive
            ));
        }
        if ($sources === []) {
            return $this;
        }

        $directives = $this->directives;
        $directives[$directive] = array_values(array_unique([
            ...array_filter($this->directives[$directive], static fn (string $source): bool => !self::isNone($source)),
            ...$sources,
        ]));

        return new self($directives);
    }

    /**
     * @throws InvalidArgumentException If the name is not a directive name.
     */
    public function without(string $directive): self
    {
        $directives = $this->directives;
        unset($directives[self::directive($directive)]);

        return new self($directives);
    }

    public function has(string $directive): bool
    {
        return isset($this->directives[strtolower($directive)]);
    }

    /**
     * @return list<string> Empty when the policy does not have the directive.
     */
    public function sources(string $directive): array
    {
        return $this->directives[strtolower($directive)] ?? [];
    }

    /**
     * @return array<string, list<string>>
     */
    public function toArray(): array
    {
        return $this->directives;
    }

    public function headerValue(): string
    {
        $parts = [];
        foreach ($this->directives as $name => $sources) {
            $parts[] = implode(' ', [$name, ...$sources]);
        }

        return implode('; ', $parts);
    }

    /**
     * Keywords are matched without regard to case.
     */
    public static function isNone(string $source): bool
    {
        return strcasecmp($source, self::NONE) === 0;
    }

    private static function directive(string $name): string
    {
        $name = strtolower($name);
        if (preg_match('/^[a-z][a-z0-9-]*$/D', $name) !== 1) {
            throw new InvalidArgumentException(sprintf(
                '%s is not a Content-Security-Policy directive name: letters, digits and hyphens only,'
                . ' e.g. "img-src".',
                json_encode($name, JSON_INVALID_UTF8_SUBSTITUTE)
            ));
        }

        return $name;
    }

    /**
     * @param array<mixed> $sources
     * @return list<string>
     */
    private static function sourceList(string $directive, array $sources): array
    {
        $quoted = str_contains($directive, '-src') || in_array($directive, self::SOURCE_LISTS, true);

        foreach ($sources as $source) {
            // The visible ASCII characters a directive's value may hold: no whitespace, comma or semicolon.
            if (!is_string($source) || preg_match('/^[\x21-\x2B\x2D-\x3A\x3C-\x7E]+$/D', $source) !== 1) {
                throw new InvalidArgumentException(sprintf(
                    '%s cannot be a source of the Content-Security-Policy directive "%s": a source is one'
                    . ' non-empty entry of visible ASCII characters, without whitespace, "," or ";".',
                    json_encode($source, JSON_INVALID_UTF8_SUBSTITUTE),
                    $directive
                ));
            }
            // Unquoted, a browser reads the keyword as a host name.
            if ($quoted && preg_match(self::KEYWORD, $source) === 1) {
                throw new InvalidArgumentException(sprintf(
                    'The Content-Security-Policy keyword %1$s in "%2$s" must be written with its single'
                    . ' quotes: "\'%1$s\'".',
                    $source,
                    $directive
                ));
            }
        }

        if (count($sources) > 1 && array_filter($sources, self::isNone(...)) !== []) {
            throw new InvalidArgumentException(sprintf(
                'The Content-Security-Policy directive "%s" combines \'none\' with other sources; browsers'
                . ' would ignore the \'none\'. Leave one or the other out.',
                $directive
            ));
        }

        return array_values($sources);
    }
}
