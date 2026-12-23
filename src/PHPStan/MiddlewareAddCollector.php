<?php

declare(strict_types=1);

namespace CrisperCode\PHPStan;

use CrisperCode\Middleware\ErrorMiddleware;
use CrisperCode\Middleware\RequestResetMiddleware;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\MethodCall;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Type\ObjectType;
use Slim\App;
use Slim\Csrf\Guard;

/**
 * Records every call that adds a middleware to what is certainly a `Slim\App`, with the kind of thing added.
 *
 * The position is what MiddlewareStatementCollector knows the same call by. The app is null when it is not
 * a plain variable or property of `$this`.
 *
 * @phpstan-type Call array{position: int, line: int, app: string|null, kind: string}
 * @implements Collector<MethodCall, Call>
 */
final class MiddlewareAddCollector implements Collector
{
    public const string GUARD = 'guard';
    public const string RESET = 'reset';
    /** The framework's or Slim's, or a subclass of either. An app's own is one of the others. */
    public const string ERROR = 'error';
    public const string OTHER = 'other';
    /** Could be any of the above at runtime. */
    public const string UNKNOWN = 'unknown';

    /** Slim's methods that add to the app's stack, with what each adds: null where its argument says. */
    private const array METHODS = [
        'add' => null,
        'addmiddleware' => null,
        'adderrormiddleware' => self::ERROR,
        'addroutingmiddleware' => self::OTHER,
        'addbodyparsingmiddleware' => self::OTHER,
    ];

    private const array KNOWN = [
        RequestResetMiddleware::class => self::RESET,
        Guard::class => self::GUARD,
        ErrorMiddleware::class => self::ERROR,
        \Slim\Middleware\ErrorMiddleware::class => self::ERROR,
    ];

    public function __construct(private readonly ReflectionProvider $reflectionProvider)
    {
    }

    public function getNodeType(): string
    {
        return MethodCall::class;
    }

    /**
     * @return Call|null
     */
    public function processNode(Node $node, Scope $scope): ?array
    {
        // A trait's code is analysed as part of each class using it: the scope names that class's file, the
        // node a position in the trait's file, and the two cannot be put together.
        if ($scope->isInTrait() || !self::isCandidate($node) || !$this->isApp($node->var, $scope)) {
            return null;
        }

        return [
            'position' => self::position($node),
            'line' => $node->name->getStartLine(),
            'app' => self::receiver($node->var),
            'kind' => self::METHODS[$node->name->toLowerString()] ?? $this->added($node, $scope),
        ];
    }

    /**
     * Whether the call has the name of one of Slim's methods that add to the app's stack.
     *
     * @phpstan-assert-if-true Node\Identifier $call->name
     */
    public static function isCandidate(MethodCall $call): bool
    {
        return $call->name instanceof Node\Identifier
            && array_key_exists($call->name->toLowerString(), self::METHODS);
    }

    /**
     * What both collectors know a call by: where its method name starts in the file.
     */
    public static function position(MethodCall $call): int
    {
        return $call->name->getStartFilePos();
    }

    private function isApp(Expr $expr, Scope $scope): bool
    {
        return (new ObjectType(App::class))->isSuperTypeOf($scope->getType($expr))->yes();
    }

    private static function receiver(Expr $expr): ?string
    {
        // add() returns the app, so a chained call is on the app the chain starts from. Where the chain
        // goes through something else, the rule finds a call in it that is not on an app.
        while (
            $expr instanceof MethodCall
            && self::isCandidate($expr)
            && self::METHODS[$expr->name->toLowerString()] === null
        ) {
            $expr = $expr->var;
        }

        if ($expr instanceof Expr\Variable && is_string($expr->name)) {
            return '$' . $expr->name;
        }

        if (
            $expr instanceof Expr\PropertyFetch
            && $expr->var instanceof Expr\Variable
            && $expr->var->name === 'this'
            && $expr->name instanceof Node\Identifier
        ) {
            return '$this->' . $expr->name->toString();
        }

        return null;
    }

    private function added(MethodCall $call, Scope $scope): string
    {
        // Anything but one plain argument: none, an unpacked one, or the placeholder of add(...).
        $argument = $call->args[0] ?? null;
        if (!$argument instanceof Node\Arg || $argument->unpack) {
            return self::UNKNOWN;
        }

        // Foo::class is a constant string too. A union gives its strings, or its classes, only when every
        // type in it has some, so one that may also be null or anything else is unknown.
        $type = $scope->getType($argument->value);

        $strings = $type->getConstantStrings();
        if (count($strings) === 1) {
            return $this->classify($strings[0]->getValue());
        }

        $classes = $type->getObjectClassNames();
        if (count($classes) === 1) {
            return $this->classify($classes[0]);
        }

        return self::UNKNOWN;
    }

    private function classify(string $class): string
    {
        // Slim asks the container for a string, so one that names no class may be the id of anything.
        if (!$this->reflectionProvider->hasClass($class)) {
            return self::UNKNOWN;
        }

        $reflection = $this->reflectionProvider->getClass($class);
        foreach (self::KNOWN as $known => $kind) {
            if ($reflection->is($known)) {
                return $kind;
            }
        }

        // What the container gives for an interface, or what a variable typed as one holds, can be anything.
        // So can what a middleware written in place does, resetting the guard included.
        if ($reflection->isInterface() || $reflection->isAnonymous() || $reflection->is(\Closure::class)) {
            return self::UNKNOWN;
        }

        return self::OTHER;
    }
}
