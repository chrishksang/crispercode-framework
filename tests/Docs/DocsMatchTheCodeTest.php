<?php

declare(strict_types=1);

namespace Tests\CrisperCode\Docs;

use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Fails when the guides name something the code no longer has, or link to a heading that is gone.
 *
 * UPGRADING.md names removed things on purpose, so only its links are checked.
 */
class DocsMatchTheCodeTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../..';

    /** Methods the guides name that belong to Slim, Twig, the browser or the app. */
    private const array NOT_OURS = ['add', 'addGlobal', 'buildApp', 'fetch', 'resetGlobals'];

    /** @var array<string, class-string>|null */
    private static ?array $classes = null;

    /**
     * @return iterable<string, array{string}>
     */
    public static function guides(): iterable
    {
        foreach (['README.md', ...self::docs()] as $file) {
            yield $file => [$file];
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function documents(): iterable
    {
        yield from self::guides();
        yield 'UPGRADING.md' => ['UPGRADING.md'];
    }

    #[DataProvider('documents')]
    public function testEveryRelativeLinkResolves(string $file): void
    {
        $broken = [];
        preg_match_all('/\]\((?!https?:)([^)#]*)(?:#([^)]+))?\)/', self::prose($file), $links, PREG_SET_ORDER);
        foreach ($links as $link) {
            $target = $link[1] === '' ? $file : ltrim(dirname($file) . '/' . $link[1], './');
            $target = (string) preg_replace('~[^/]+/\.\./~', '', $target);
            if (
                !is_file(self::ROOT . '/' . $target)
                || (isset($link[2]) && !in_array($link[2], self::anchors($target), true))
            ) {
                $broken[] = $link[0];
            }
        }

        $this->assertSame([], $broken);
    }

    #[DataProvider('guides')]
    public function testEveryMemberNamedInTheTextExists(string $file): void
    {
        $unknown = [];
        preg_match_all('/`(?:[A-Za-z]+\\\\)*([A-Z]\w+)(?:::(\w+))?[^`]*`/', self::prose($file), $names, PREG_SET_ORDER);
        foreach ($names as $name) {
            $class = self::classes()[$name[1]] ?? null;
            if (isset($name[2]) && ($class === null || !self::hasMember($class, $name[2]))) {
                $unknown[] = $name[0];
            }
        }

        $methods = array_merge(self::NOT_OURS, ...array_map(get_class_methods(...), array_values(self::classes())));
        preg_match_all('/`(\w+)\([^`]*`/', self::prose($file), $calls);
        foreach ($calls[1] as $call) {
            if (!in_array($call, $methods, true) && !function_exists($call)) {
                $unknown[] = $call . '()';
            }
        }

        $this->assertSame([], $unknown);
    }

    /**
     * Checks static members, named arguments and constructorParameter() names of the framework's classes.
     */
    #[DataProvider('guides')]
    public function testEverySampleUsesTheCodeAsItIs(string $file): void
    {
        $problems = [];
        preg_match_all('/^```php\n(.*?)^```/ms', self::read($file), $samples);
        foreach ($samples[1] as $sample) {
            $problems = [...$problems, ...self::problemsIn(self::parse($sample))];
        }

        $this->assertSame([], $problems);
    }

    public function testEveryEnvironmentVariableTheFrameworkReadsIsDocumented(): void
    {
        $source = '';
        foreach (self::classes() as $class) {
            $source .= file_get_contents((string) (new \ReflectionClass($class))->getFileName());
        }
        preg_match_all('/\b(?:getenv|self::env)\(\'([A-Z_]+)\'\)/i', $source, $read);
        $this->assertContains('TRUSTED_PROXIES', $read[1]);
        $this->assertContains('APP_VERSION', $read[1]);

        $guides = implode('', array_map(self::read(...), self::docs()));
        $undocumented = array_filter(
            array_unique($read[1]),
            static fn (string $name): bool => !str_contains($guides, "`{$name}`")
        );

        $this->assertSame([], array_values($undocumented));
    }

    public function testEveryGuideNamedInTheSourceExists(): void
    {
        $missing = [];
        foreach (self::classes() as $class) {
            $source = (string) file_get_contents((string) (new \ReflectionClass($class))->getFileName());
            preg_match_all('~docs/[\w-]+\.md~', $source, $guides);
            $missing = [...$missing, ...array_diff($guides[0], self::docs())];
        }

        $this->assertSame([], $missing);
    }

    /**
     * @param array<Node> $nodes
     * @return list<string>
     */
    private static function problemsIn(array $nodes): array
    {
        $problems = [];
        $finder = new NodeFinder();

        foreach ($finder->find($nodes, static fn (Node $n): bool => $n instanceof Node\Expr) as $node) {
            if (
                ($node instanceof Node\Expr\StaticCall || $node instanceof Node\Expr\ClassConstFetch)
                && $node->class instanceof Node\Name
                && $node->name instanceof Node\Identifier
            ) {
                $class = self::classes()[$node->class->getLast()] ?? null;
                $member = $node->name->toString();
                if ($class !== null && $member !== 'class' && !self::hasMember($class, $member)) {
                    $problems[] = "{$class}::{$member}";
                }
            }

            if ($node instanceof Node\Expr\New_ && $node->class instanceof Node\Name) {
                $class = self::classes()[$node->class->getLast()] ?? null;
                $names = array_filter(array_map(
                    static fn (Node\Arg|Node\VariadicPlaceholder $arg): ?string
                        => $arg instanceof Node\Arg ? $arg->name?->toString() : null,
                    $node->args
                ));
                $problems = [...$problems, ...self::missingParameters($class, $names)];
            }
        }

        foreach ($finder->findInstanceOf($nodes, Node\ArrayItem::class) as $item) {
            if (!$item->key instanceof Node\Expr\ClassConstFetch || !$item->key->class instanceof Node\Name) {
                continue;
            }
            $names = [];
            foreach ($finder->findInstanceOf([$item->value], Node\Expr\MethodCall::class) as $call) {
                $name = $call->name instanceof Node\Identifier && $call->name->toString() === 'constructorParameter'
                    ? $call->getArgs()[0]->value
                    : null;
                if ($name instanceof Node\Scalar\String_) {
                    $names[] = $name->value;
                }
            }
            $class = self::classes()[$item->key->class->getLast()] ?? null;
            $problems = [...$problems, ...self::missingParameters($class, $names)];
        }

        return $problems;
    }

    /**
     * @param class-string|null $class
     * @param array<string> $names
     * @return list<string>
     */
    private static function missingParameters(?string $class, array $names): array
    {
        if ($class === null) {
            return [];
        }

        $parameters = array_map(
            static fn (\ReflectionParameter $parameter): string => $parameter->getName(),
            (new \ReflectionClass($class))->getConstructor()?->getParameters() ?? []
        );

        return array_map(
            static fn (string $name): string => "{$class}::__construct({$name}:)",
            array_values(array_diff($names, $parameters))
        );
    }

    /**
     * A sample is statements, container definitions or a method.
     *
     * @return array<Node>
     */
    private static function parse(string $sample): array
    {
        $parser = (new ParserFactory())->createForHostVersion();
        $message = '';
        foreach ([$sample, "return [{$sample}];", "class Sample {{$sample}}"] as $code) {
            try {
                return $parser->parse("<?php\n" . $code) ?? [];
            } catch (\PhpParser\Error $e) {
                $message = $message === '' ? $e->getMessage() : $message;
            }
        }

        self::fail("A sample does not parse ({$message}):\n{$sample}");
    }

    /**
     * @param class-string $class
     */
    private static function hasMember(string $class, string $member): bool
    {
        $reflection = new \ReflectionClass($class);

        return $reflection->hasMethod($member) || $reflection->hasConstant($member) || $reflection->hasProperty($member);
    }

    /**
     * @return array<string, class-string> The framework's classes by short name.
     */
    private static function classes(): array
    {
        if (self::$classes !== null) {
            return self::$classes;
        }

        self::$classes = [];
        $source = (string) realpath(self::ROOT . '/src');
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($files as $file) {
            $class = 'CrisperCode\\' . strtr(substr((string) $file, strlen($source) + 1, -4), '/', '\\');
            // Loading a PHPStan rule outside PHPStan can fail on its interfaces, and no guide names one.
            if (!str_contains($class, '\\PHPStan\\') && (class_exists($class) || interface_exists($class))) {
                self::$classes[basename((string) $file, '.php')] = $class;
            }
        }

        return self::$classes;
    }

    /**
     * @return list<string>
     */
    private static function anchors(string $file): array
    {
        preg_match_all('/^#+ (.+)$/m', self::prose($file), $headings);

        return array_map(
            static fn (string $heading): string
                => str_replace(' ', '-', (string) preg_replace('/[^\w\- ]/', '', strtolower($heading))),
            $headings[1]
        );
    }

    private static function prose(string $file): string
    {
        return (string) preg_replace('/^```.*?^```$/ms', '', self::read($file));
    }

    private static function read(string $file): string
    {
        return (string) file_get_contents(self::ROOT . '/' . $file);
    }

    /**
     * @return list<string>
     */
    private static function docs(): array
    {
        return array_map(
            static fn (string $path): string => 'docs/' . basename($path),
            glob(self::ROOT . '/docs/*.md') ?: []
        );
    }
}
