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
    /** An error middleware going by its name alone, e.g. an app's own. */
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
        if (!self::isCandidate($node) || !$this->isApp($node->var, $scope)) {
            return null;
        }

        [$kind, $class] = $this->added($node, $scope);

        return [
            $node->name->getStartFilePos(),
            $node->name->getStartLine(),
            $this->receiver($node->var, $scope),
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
            && !$call->isFirstClassCallable()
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

    private function receiver(Expr $expr, Scope $scope): ?string
    {
        // add() returns the app, so a chained call is on the app the chain starts from.
        while (
            $expr instanceof MethodCall
            && $expr->name instanceof Node\Identifier
            && in_array($expr->name->toLowerString(), ['add', 'addmiddleware'], true)
            && $this->isApp($expr->var, $scope)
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

        $argument = $call->getArgs()[0] ?? null;
        if ($argument === null || $argument->unpack) {
            return [self::UNKNOWN, ''];
        }

        $value = $argument->value;
        if (
            $value instanceof Expr\ClassConstFetch
            && $value->class instanceof Node\Name
            && $value->name instanceof Node\Identifier
            && $value->name->toLowerString() === 'class'
        ) {
            return $this->classify($scope->resolveName($value->class));
        }

        $type = $scope->getType($value);

        $strings = $type->getConstantStrings();
        if (count($strings) === 1 && $type->isConstantScalarValue()->yes()) {
            $class = ltrim($strings[0]->getValue(), '\\');

            // Slim asks the container for a string, so one that names no class may be the id of anything.
            return $this->reflectionProvider->hasClass($class) ? $this->classify($class) : [self::UNKNOWN, ''];
        }

        $classes = $type->getObjectClassNames();
        if (count($classes) === 1 && $type->isObject()->yes()) {
            return $this->classify($classes[0]);
        }

        return [self::UNKNOWN, ''];
    }

    /**
     * @return array{string, string}
     */
    private function classify(string $class): array
    {
        foreach (self::KNOWN as $known => $kind) {
            if ($this->is($class, $known)) {
                return [$kind, $known];
            }
        }

        // What the container gives for an interface, or what a variable typed as one holds, can be anything.
        if ($this->reflectionProvider->hasClass($class) && $this->reflectionProvider->getClass($class)->isInterface()) {
            return [self::UNKNOWN, ''];
        }
        foreach (array_keys(self::KNOWN) as $known) {
            if ($this->is($known, $class)) {
                return [self::UNKNOWN, ''];
            }
        }

        return [str_ends_with($class, 'ErrorMiddleware') ? self::ERROR_BY_NAME : self::OTHER, $class];
    }

    /**
     * Whether the class is the other or extends it; by name alone when either cannot be found.
     */
    private function is(string $class, string $other): bool
    {
        if ($this->reflectionProvider->hasClass($class) && $this->reflectionProvider->hasClass($other)) {
            return $this->reflectionProvider->getClass($class)->is($other);
        }

        return strcasecmp($class, $other) === 0;
    }
}
