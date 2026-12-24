<?php

declare(strict_types=1);

namespace CrisperCode\PHPStan;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Stmt;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;
use PHPStan\Node\FileNode;

/**
 * Records where in a file's statement lists the calls that may add a middleware stand, which the calls
 * themselves cannot tell: MiddlewareOrderRule only trusts the order of calls that are statements of one list.
 *
 * A list is the top level of a file or namespace, or the body of a function, method or closure; only those
 * with a statement that is such a call are given. Each statement is given as the calls it consists of, the
 * calls buried deeper in it, and whether it is plain: nothing but such calls, with arguments that run no code.
 * A call is given as its MiddlewareAddCollector::position().
 *
 * @phpstan-type Statement array{direct: list<int>, nested: list<int>, plain: bool}
 * @implements Collector<FileNode, list<list<Statement>>>
 */
final class MiddlewareStatementCollector implements Collector
{
    /** What an argument may be made of for it to do nothing but name what is added. */
    private const array INERT = [
        Node\Arg::class,
        Node\Identifier::class,
        Node\Name::class,
        Node\Scalar::class,
        Expr\ClassConstFetch::class,
        Expr\ConstFetch::class,
        Expr\PropertyFetch::class,
        Expr\Variable::class,
    ];

    public function getNodeType(): string
    {
        return FileNode::class;
    }

    /**
     * @return list<list<Statement>>|null
     */
    public function processNode(Node $node, Scope $scope): ?array
    {
        $lists = [];
        $this->statementList($node->getNodes(), $lists);

        return $lists === [] ? null : $lists;
    }

    /**
     * @param Node[] $nodes
     * @param list<list<Statement>> $lists
     */
    private function statementList(array $nodes, array &$lists): void
    {
        $statements = [];
        $holdsCall = false;

        foreach ($nodes as $node) {
            if ($node instanceof Stmt\Namespace_) {
                $this->statementList($node->stmts, $lists);
                continue;
            }

            $direct = [];
            $nested = [];
            $plain = true;

            // A chain of calls runs from the innermost out.
            $expr = $node instanceof Stmt\Expression ? $node->expr : null;
            while ($expr instanceof MethodCall && MiddlewareAddCollector::isCandidate($expr)) {
                array_unshift($direct, MiddlewareAddCollector::position($expr));
                $this->scan($expr->args, $nested, $plain, $lists);
                $expr = $expr->var;
            }

            if ($direct === []) {
                $plain = false;
                $expr = $node;
            } else {
                $holdsCall = true;
            }
            // What the chain starts from, or all of a statement that is no such chain.
            $this->scanNode($expr, $nested, $plain, $lists);

            $statements[] = ['direct' => $direct, 'nested' => $nested, 'plain' => $plain];
        }

        if ($holdsCall) {
            $lists[] = $statements;
        }
    }

    /**
     * @param array<mixed> $nodes
     * @param list<int> $nested
     * @param bool $inert Set to false when a node is found that may run code.
     * @param list<list<Statement>> $lists
     */
    private function scan(array $nodes, array &$nested, bool &$inert, array &$lists): void
    {
        foreach ($nodes as $node) {
            if ($node instanceof Node) {
                $this->scanNode($node, $nested, $inert, $lists);
            } elseif (is_array($node)) {
                $this->scan($node, $nested, $inert, $lists);
            }
        }
    }

    /**
     * @param list<int> $nested
     * @param list<list<Statement>> $lists
     */
    private function scanNode(Node $node, array &$nested, bool &$inert, array &$lists): void
    {
        if ($inert && !array_any(self::INERT, static fn (string $class): bool => $node instanceof $class)) {
            $inert = false;
        }

        // Runs at another time than the statement it is written in: a list of its own.
        if ($node instanceof Node\FunctionLike && !$node instanceof Expr\ArrowFunction) {
            $this->statementList($node->getStmts() ?? [], $lists);
            return;
        }

        if ($node instanceof MethodCall && MiddlewareAddCollector::isCandidate($node)) {
            $nested[] = MiddlewareAddCollector::position($node);
        }

        foreach ($node->getSubNodeNames() as $name) {
            $sub = $node->$name;
            if ($sub instanceof Node) {
                $this->scanNode($sub, $nested, $inert, $lists);
            } elseif (is_array($sub)) {
                $this->scan($sub, $nested, $inert, $lists);
            }
        }
    }
}
