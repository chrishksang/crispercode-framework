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
 * Only a run of calls is judged: statements that follow one another in one statement list, each nothing but
 * calls adding to the same variable or property of `$this`, with arguments that name a class and run no
 * code. Any other statement ends the run, since it may add to the app, hand it on or replace it, and what
 * is added before or after the run is not known. An app with a call that cannot be read anywhere in the
 * list (in a condition or loop, or adding a closure, a container id or a value of no one class) is left alone.
 *
 * @phpstan-import-type StatementList from MiddlewareStatementCollector
 * @phpstan-type Add array{line: int, kind: string, class: string}
 * @phpstan-type Run array{app: string, adds: list<Add>, endsList: bool, reset: bool}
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

            foreach ($collected as $lists) {
                foreach ($lists as $list) {
                    foreach ($this->runs($list, $callsAt) as $run) {
                        array_push($errors, ...$this->judge($file, $run));
                    }
                }
            }
        }

        return $errors;
    }

    /**
     * @param StatementList $list
     * @param array<int, array{int, int, string|null, string, string}> $callsAt
     * @return list<Run> The runs of the apps that can be judged.
     */
    private function runs(array $list, array $callsAt): array
    {
        [$statements, $listEndsThere] = $list;
        /** @var list<array{app: string, adds: list<Add>, endsList: bool}> $runs */
        $runs = [];
        $notJudged = [];
        // The apps given a reset anywhere in the list, in a run or not.
        $reset = [];
        // The app the statement before added to, when it was a plain one.
        $current = null;

        foreach ($statements as $index => [$direct, $nested, $plain]) {
            $app = null;
            $adds = [];
            foreach ([...$direct, ...$nested] as $position) {
                if (!isset($callsAt[$position])) {
                    // Not a call on a Slim app, so the statement is not one app's alone.
                    $plain = false;
                    continue;
                }
                [, $line, $app, $kind, $class] = $callsAt[$position];
                // Added to an app that cannot be told from the others in this list.
                if ($app === null) {
                    return [];
                }
                if ($kind === MiddlewareAddCollector::UNKNOWN || in_array($position, $nested, true)) {
                    $notJudged[$app] = true;
                }
                if ($kind === MiddlewareAddCollector::RESET) {
                    $reset[$app] = true;
                }
                $adds[] = ['line' => $line, 'kind' => $kind, 'class' => $class];
            }

            // Plain, so every call in it is one of a chain on the same app.
            if (!$plain || $app === null) {
                $current = null;
                continue;
            }

            if ($app !== $current) {
                $runs[] = ['app' => $app, 'adds' => [], 'endsList' => false];
                $current = $app;
            }
            $run = array_key_last($runs);
            array_push($runs[$run]['adds'], ...$adds);
            $runs[$run]['endsList'] = $listEndsThere && $index === array_key_last($statements);
        }

        $judged = [];
        foreach ($runs as $run) {
            if (!isset($notJudged[$run['app']])) {
                $judged[] = ['reset' => isset($reset[$run['app']])] + $run;
            }
        }

        return $judged;
    }

    /**
     * @param Run $run Its adds are in the order they are added, which is the reverse of the order they run in.
     * @return list<IdentifierRuleError>
     */
    private function judge(string $file, array $run): array
    {
        ['app' => $app, 'adds' => $adds] = $run;
        $errors = [];
        $guard = null;
        $resets = [];
        $resetAfterGuard = false;
        // What stands outside each add: the error middleware added after it, if any. For the guard, only
        // one the rule knows for certain says that the stack is finished here.
        $errorMiddlewareAfter = [];
        $knownErrorMiddlewareAfter = [];
        $anyAfter = false;
        $knownAfter = false;

        foreach (array_reverse($adds, true) as $position => $add) {
            $errorMiddlewareAfter[$position] = $anyAfter;
            $knownErrorMiddlewareAfter[$position] = $knownAfter;
            $knownAfter = $knownAfter || $add['kind'] === MiddlewareAddCollector::ERROR;
            $anyAfter = $knownAfter || $anyAfter || $add['kind'] === MiddlewareAddCollector::ERROR_BY_NAME;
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

            // An error middleware after the guard says the stack is finished here, so a reset would be here
            // too: everything from the guard to it is in this run. One added to the same variable elsewhere
            // in the list is in the wrong place only if that is still the same app.
            if (!$run['reset'] && $knownErrorMiddlewareAfter[$guard]) {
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

        // Whatever follows the run in its list may add the error middleware that goes around the reset.
        if (!$run['endsList']) {
            return $errors;
        }

        foreach ($resets as $reset) {
            // A class merely named like an error middleware is reason enough to say nothing when it is
            // added after the reset, and no reason to report when it is added before.
            if ($errorMiddlewareAfter[$reset]) {
                continue;
            }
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
