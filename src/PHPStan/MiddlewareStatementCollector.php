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
 * A list is the top level of a file or namespace, or the body of a function, method or closure. Each is
 * given as its statements from the first to the last that holds such a call, and whether the list ends
 * there. Each statement is given as the calls it consists of, the calls buried deeper in it, and whether it
 * is plain: nothing but such calls, with arguments that run no code.
 *
 * @phpstan-type Statement array{list<int>, list<int>, bool}
 * @phpstan-type StatementList array{list<Statement>, bool}
 * @implements Collector<FileNode, list<StatementList>>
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
     * @return list<StatementList>|null
     */
    public function processNode(Node $node, Scope $scope): ?array
    {
        $lists = [];
        $this->statementList($node->getNodes(), $lists);

        return $lists === [] ? null : $lists;
    }

    /**
     * @param Node[] $nodes
     * @param list<StatementList> $lists
     */
    private function statementList(array $nodes, array &$lists): void
    {
        $statements = [];
        $first = null;
        $last = null;
        $endsThere = true;

        foreach ($nodes as $node) {
            if ($node instanceof Stmt\Namespace_) {
                $this->statementList($node->stmts, $lists);
                continue;
            }

            $direct = [];
            $nested = [];
            $plain = false;

            $expr = $node instanceof Stmt\Expression ? $node->expr : null;
            if ($expr instanceof MethodCall && MiddlewareAddCollector::isCandidate($expr)) {
                $plain = true;
                // A chain of calls runs from the innermost out.
                while ($expr instanceof MethodCall && MiddlewareAddCollector::isCandidate($expr)) {
                    array_unshift($direct, $expr->name->getStartFilePos());
                    $this->scan($expr->args, $nested, $plain, $lists);
                    $expr = $expr->var;
                }
                $this->scan([$expr], $nested, $plain, $lists);
            } else {
                $this->scan([$node], $nested, $plain, $lists);
            }

            if ($direct !== [] || $nested !== []) {
                $first ??= count($statements);
                $last = count($statements);
                $endsThere = true;
            } elseif (!self::leavesTheAppAlone($node)) {
                $endsThere = false;
            }
            $statements[] = [$direct, $nested, $plain];
        }

        if ($first !== null) {
            $lists[] = [array_slice($statements, $first, $last - $first + 1), $endsThere];
        }
    }

    /**
     * Whether the statement does nothing, or only ends the list by returning a variable or nothing.
     */
    private static function leavesTheAppAlone(Node $statement): bool
    {
        if ($statement instanceof Stmt\Return_) {
            return !$statement->expr instanceof Expr || $statement->expr instanceof Expr\Variable;
        }

        // A comment with no statement after it.
        return $statement instanceof Stmt\Nop;
    }

    /**
     * @param array<mixed> $nodes
     * @param list<int> $nested
     * @param bool $inert Set to false when a node is found that may run code.
     * @param list<StatementList> $lists
     */
    private function scan(array $nodes, array &$nested, bool &$inert, array &$lists): void
    {
        foreach ($nodes as $node) {
            if (is_array($node)) {
                $this->scan($node, $nested, $inert, $lists);
                continue;
            }
            if (!$node instanceof Node) {
                continue;
            }

            if (array_filter(self::INERT, static fn (string $class): bool => $node instanceof $class) === []) {
                $inert = false;
            }

            // Runs at another time than the statement it is written in: a list of its own.
            if ($node instanceof Node\FunctionLike && !$node instanceof Expr\ArrowFunction) {
                $this->statementList($node->getStmts() ?? [], $lists);
                continue;
            }

            if ($node instanceof MethodCall && MiddlewareAddCollector::isCandidate($node)) {
                $nested[] = $node->name->getStartFilePos();
            }

            foreach ($node->getSubNodeNames() as $name) {
                $this->scan([$node->$name], $nested, $inert, $lists);
            }
        }
    }
}
