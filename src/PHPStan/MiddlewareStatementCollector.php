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
 * given as its statements from the first to the last that holds such a call, and each statement as the
 * calls it consists of, the calls buried deeper in it, and the variables it mentions.
 *
 * @phpstan-type Statement array{list<int>, list<int>, list<string>}
 * @implements Collector<FileNode, list<list<Statement>>>
 */
final class MiddlewareStatementCollector implements Collector
{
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
        $first = null;
        $last = null;

        foreach ($nodes as $node) {
            if ($node instanceof Stmt\Namespace_) {
                $this->statementList($node->stmts, $lists);
                continue;
            }

            $direct = [];
            $nested = [];
            $variables = [];

            $expr = $node instanceof Stmt\Expression ? $node->expr : null;
            if ($expr instanceof MethodCall && MiddlewareAddCollector::isCandidate($expr)) {
                // A chain of calls runs from the innermost out.
                while ($expr instanceof MethodCall && MiddlewareAddCollector::isCandidate($expr)) {
                    array_unshift($direct, $expr->name->getStartFilePos());
                    $this->scan($expr->args, $nested, $variables, $lists);
                    $expr = $expr->var;
                }
                $this->scan([$expr], $nested, $variables, $lists);
            } else {
                $this->scan([$node], $nested, $variables, $lists);
            }

            if ($direct !== [] || $nested !== []) {
                $first ??= count($statements);
                $last = count($statements);
            }
            $statements[] = [$direct, $nested, array_keys($variables)];
        }

        if ($first !== null) {
            $lists[] = array_slice($statements, $first, $last - $first + 1);
        }
    }

    /**
     * @param array<mixed> $nodes
     * @param list<int> $nested
     * @param array<string, true> $variables
     * @param list<list<Statement>> $lists
     */
    private function scan(array $nodes, array &$nested, array &$variables, array &$lists): void
    {
        foreach ($nodes as $node) {
            if (is_array($node)) {
                $this->scan($node, $nested, $variables, $lists);
                continue;
            }
            if (!$node instanceof Node) {
                continue;
            }

            // Runs at another time than the statement it is written in: a list of its own.
            if ($node instanceof Node\FunctionLike && !$node instanceof Expr\ArrowFunction) {
                if ($node instanceof Expr\Closure) {
                    $this->scan($node->uses, $nested, $variables, $lists);
                }
                $this->statementList($node->getStmts() ?? [], $lists);
                continue;
            }

            if ($node instanceof MethodCall && MiddlewareAddCollector::isCandidate($node)) {
                $nested[] = $node->name->getStartFilePos();
            } elseif ($node instanceof Expr\Variable && is_string($node->name)) {
                $variables[$node->name] = true;
            }

            foreach ($node->getSubNodeNames() as $name) {
                $this->scan([$node->$name], $nested, $variables, $lists);
            }
        }
    }
}
