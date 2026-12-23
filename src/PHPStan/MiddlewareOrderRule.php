<?php

declare(strict_types=1);

namespace CrisperCode\PHPStan;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Node\CollectedDataNode;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Reports a Slim app whose add() calls put RequestResetMiddleware where it cannot do its work: after the
 * CSRF guard, outside the error middleware, or nowhere.
 *
 * Only calls that are whole statements of one statement list, on one variable or property of `$this`, with
 * an argument that names its class, are judged. An app with any other call that adds to it in the same list
 * (in a condition or loop, with a variable or a container id) is left alone.
 *
 * @phpstan-import-type Statement from MiddlewareStatementCollector
 * @phpstan-type Add array{statement: int, line: int, kind: string, class: string}
 * @implements Rule<CollectedDataNode>
 */
final class MiddlewareOrderRule implements Rule
{
    private const string TIP = 'See "Running under a long-running worker" in the crispercode/framework README.';

    public function getNodeType(): string
    {
        return CollectedDataNode::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        $calls = $node->get(MiddlewareAddCollector::class);
        $errors = [];

        foreach ($node->get(MiddlewareStatementCollector::class) as $file => $collected) {
            $callsAt = array_column($calls[$file] ?? [], null, 0);
            if ($callsAt === []) {
                continue;
            }

            foreach ($collected as $lists) {
                foreach ($lists as $statements) {
                    array_push($errors, ...$this->judgeList($file, $statements, $callsAt));
                }
            }
        }

        return $errors;
    }

    /**
     * @param list<Statement> $statements
     * @param array<int, array{int, int, string|null, string, string}> $callsAt
     * @return list<IdentifierRuleError>
     */
    private function judgeList(string $file, array $statements, array $callsAt): array
    {
        /** @var array<string, list<Add>> $adds */
        $adds = [];
        $notJudged = [];
        // Per app, the statements that are nothing but calls adding to it.
        $ownStatements = [];

        foreach ($statements as $index => [$direct, $nested]) {
            foreach ($nested as $position) {
                if (!isset($callsAt[$position])) {
                    continue;
                }
                $app = $callsAt[$position][2];
                if ($app === null) {
                    return [];
                }
                $notJudged[$app] = true;
            }

            $apps = [];
            foreach ($direct as $position) {
                if (!isset($callsAt[$position])) {
                    // Not a call on a Slim app, so the statement is not one app's alone.
                    $apps[''] = true;
                    continue;
                }
                [, $line, $app, $kind, $class] = $callsAt[$position];
                // Added to an app that cannot be told from the others in this list.
                if ($app === null) {
                    return [];
                }
                if ($kind === MiddlewareAddCollector::UNKNOWN) {
                    $notJudged[$app] = true;
                }
                $apps[$app] = true;
                $adds[$app][] = ['statement' => $index, 'line' => $line, 'kind' => $kind, 'class' => $class];
            }
            if (count($apps) === 1 && !isset($apps[''])) {
                $ownStatements[array_key_first($apps)][$index] = true;
            }
        }

        $errors = [];
        foreach ($adds as $app => $appAdds) {
            if (isset($notJudged[$app])) {
                continue;
            }
            array_push($errors, ...$this->judgeApp($file, $app, $appAdds, $statements, $ownStatements[$app] ?? []));
        }

        return $errors;
    }

    /**
     * @param list<Add> $adds In the order they are added, which is the reverse of the order they run in.
     * @param list<Statement> $statements
     * @param array<int, true> $ownStatements
     * @return list<IdentifierRuleError>
     */
    private function judgeApp(string $file, string $app, array $adds, array $statements, array $ownStatements): array
    {
        $errors = [];
        $guard = null;
        $resets = [];
        $resetAfterGuard = false;
        // What stands outside each add: the error middleware added after it, if any.
        $errorMiddleware = [];
        $errorMiddlewareAfter = null;

        foreach (array_reverse($adds, true) as $position => $add) {
            $errorMiddleware[$position] = $errorMiddlewareAfter;
            if (in_array($add['kind'], [MiddlewareAddCollector::ERROR, MiddlewareAddCollector::ERROR_BY_NAME], true)) {
                $errorMiddlewareAfter = $position;
            }
        }
        foreach ($adds as $position => $add) {
            if ($add['kind'] === MiddlewareAddCollector::GUARD) {
                $guard = $position;
                $resetAfterGuard = false;
            } elseif ($add['kind'] === MiddlewareAddCollector::RESET) {
                $resets[] = $position;
                $resetAfterGuard = true;
            }
        }

        if ($guard !== null && !$resetAfterGuard) {
            foreach ($resets as $reset) {
                $errors[] = $this->error(
                    'crispercode.middlewareOrder.resetAfterGuard',
                    'CrisperCode\Middleware\RequestResetMiddleware is added before Slim\Csrf\Guard, so it runs'
                    . ' after the guard and throws. Move it straight after ' . $app . '->add(Guard::class).',
                    $file,
                    $adds[$reset]['line']
                );
            }

            $outside = $errorMiddleware[$guard];
            // An error middleware after the guard says the stack is finished here, so a reset would be here
            // too, unless something in between was handed the app and may have added it.
            if (
                $resets === []
                && $outside !== null
                && !$this->appIsUsedBetween(
                    $app,
                    $statements,
                    $ownStatements,
                    $adds[$guard]['statement'],
                    $adds[$outside]['statement']
                )
            ) {
                $errors[] = $this->error(
                    'crispercode.middlewareOrder.resetMissing',
                    'Slim\Csrf\Guard is added without CrisperCode\Middleware\RequestResetMiddleware, so a'
                    . ' long-running worker keeps its CSRF tokens from one request to the next. Add '
                    . $app . '->add(RequestResetMiddleware::class) straight after it.',
                    $file,
                    $adds[$guard]['line']
                );
            }
        }

        foreach ($resets as $reset) {
            if ($errorMiddleware[$reset] !== null) {
                continue;
            }
            // Only one the rule knows for certain: a class merely named like an error middleware may be
            // something else, with the real one added where the rule cannot see it.
            $inside = null;
            foreach (array_slice($adds, 0, $reset) as $add) {
                if ($add['kind'] === MiddlewareAddCollector::ERROR) {
                    $inside = $add['class'];
                }
            }
            if ($inside !== null) {
                $errors[] = $this->error(
                    'crispercode.middlewareOrder.resetOutsideErrorMiddleware',
                    'CrisperCode\Middleware\RequestResetMiddleware is added after ' . $inside . ', so it runs'
                    . ' outside the error middleware. Add the error middleware after it.',
                    $file,
                    $adds[$reset]['line']
                );
            }
        }

        return $errors;
    }

    /**
     * @param list<Statement> $statements
     * @param array<int, true> $ownStatements
     */
    private function appIsUsedBetween(string $app, array $statements, array $ownStatements, int $from, int $to): bool
    {
        $variable = explode('->', substr($app, 1))[0];

        for ($index = $from + 1; $index < $to; $index++) {
            if (!isset($ownStatements[$index]) && in_array($variable, $statements[$index][2], true)) {
                return true;
            }
        }

        return false;
    }

    private function error(string $identifier, string $message, string $file, int $line): IdentifierRuleError
    {
        return RuleErrorBuilder::message($message)
            ->identifier($identifier)
            ->tip(self::TIP)
            ->file($file)
            ->line($line)
            ->build();
    }
}
