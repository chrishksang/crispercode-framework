<?php

declare(strict_types=1);

namespace CrisperCode\PHPStan;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\MethodCall;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Type\ObjectType;

/**
 * Records every call that adds a middleware to what is certainly a `Slim\App`, with what is added.
 *
 * @implements Collector<MethodCall, array{int, int, string|null, string, string}>
 */
final class MiddlewareAddCollector implements Collector
{
    public const string GUARD = 'guard';
    public const string RESET = 'reset';
    public const string ERROR = 'error';
    /** An error middleware going by its name alone, e.g. an app's own: never enough to report anything. */
    public const string ERROR_BY_NAME = 'errorByName';
    public const string OTHER = 'other';
    /** Could be any of the above at runtime. */
    public const string UNKNOWN = 'unknown';

    private const string APP = 'Slim\App';

    private const array KNOWN = [
        'CrisperCode\Middleware\RequestResetMiddleware' => self::RESET,
        'Slim\Csrf\Guard' => self::GUARD,
        'CrisperCode\Middleware\ErrorMiddleware' => self::ERROR,
        'Slim\Middleware\ErrorMiddleware' => self::ERROR,
    ];

    public function __construct(private readonly ReflectionProvider $reflectionProvider)
    {
    }

    public function getNodeType(): string
    {
        return MethodCall::class;
    }

    /**
     * @return array{int, int, string|null, string, string}|null Where the method name starts and its line,
     *         the app (null when it is not a plain variable or property of `$this`), the kind, the class.
     */
    public function processNode(Node $node, Scope $scope): ?array
    {
        // A trait's code is analysed as part of each class using it: the scope names that class's file, the
        // node a position in the trait's file, and the two cannot be put together.
        if ($scope->isInTrait() || !self::isCandidate($node) || !$this->isApp($node->var, $scope)) {
            return null;
        }

        [$kind, $class] = $this->added($node, $scope);

        return [
            $node->name->getStartFilePos(),
            $node->name->getStartLine(),
            self::receiver($node->var),
            $kind,
            $class,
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
            && in_array($call->name->toLowerString(), [
                'add',
                'addmiddleware',
                'adderrormiddleware',
                'addroutingmiddleware',
                'addbodyparsingmiddleware',
            ], true);
    }

    private function isApp(Expr $expr, Scope $scope): bool
    {
        return (new ObjectType(self::APP))->isSuperTypeOf($scope->getType($expr))->yes();
    }

    private static function receiver(Expr $expr): ?string
    {
        // add() returns the app, so a chained call is on the app the chain starts from. Where the chain
        // goes through something else, the rule finds a call in it that is not on an app.
        while (
            $expr instanceof MethodCall
            && $expr->name instanceof Node\Identifier
            && in_array($expr->name->toLowerString(), ['add', 'addmiddleware'], true)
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

    /**
     * @return array{string, string} Kind and class name.
     */
    private function added(MethodCall $call, Scope $scope): array
    {
        $method = $call->name instanceof Node\Identifier ? $call->name->toLowerString() : '';
        if ($method === 'adderrormiddleware') {
            return [self::ERROR, 'Slim\Middleware\ErrorMiddleware'];
        }
        if ($method !== 'add' && $method !== 'addmiddleware') {
            return [self::OTHER, ''];
        }

        // Anything but one plain argument: none, an unpacked one, or the placeholder of add(...).
        $argument = $call->args[0] ?? null;
        if (!$argument instanceof Node\Arg || $argument->unpack) {
            return [self::UNKNOWN, ''];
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

        return [self::UNKNOWN, ''];
    }

    /**
     * @return array{string, string}
     */
    private function classify(string $class): array
    {
        // Slim asks the container for a string, so one that names no class may be the id of anything.
        if (!$this->reflectionProvider->hasClass($class)) {
            return [self::UNKNOWN, ''];
        }

        $reflection = $this->reflectionProvider->getClass($class);
        foreach (self::KNOWN as $known => $kind) {
            if ($reflection->is($known)) {
                return [$kind, $known];
            }
        }

        // What the container gives for an interface, or what a variable typed as one holds, can be anything.
        // So can what a middleware written in place does, resetting the guard included.
        if ($reflection->isInterface() || $reflection->isAnonymous() || $reflection->is(\Closure::class)) {
            return [self::UNKNOWN, ''];
        }

        return [str_ends_with($class, 'ErrorMiddleware') ? self::ERROR_BY_NAME : self::OTHER, $class];
    }
}
