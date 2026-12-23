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
 * Reports a Slim app whose add() calls put RequestResetMiddleware after the CSRF guard, where it throws, or
 * leave it out of a stack that has the guard. A reset added outside the error middleware is not reported:
 * what is added after the calls the rule can read is for a test that runs the stack to see.
 *
 * Only a run of calls is judged: statements that follow one another in one statement list, each nothing but
 * calls adding to the same variable or property of `$this`, with arguments that name a class and run no
 * code. Any other statement ends the run, since it may add to the app, hand it on or replace it, and what
 * is added before or after the run is not known. An app with a call that cannot be read anywhere in the
 * list (in a condition or loop, or adding a closure, a container id or a value of no one class) is left alone.
 *
 * @phpstan-import-type Call from MiddlewareAddCollector
 * @phpstan-import-type Statement from MiddlewareStatementCollector
 * @phpstan-type Add array{line: int, kind: string}
 * @phpstan-type Run array{app: string, adds: list<Add>, reset: bool}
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
            $callsAt = array_column($calls[$file] ?? [], null, 'position');

            foreach ($collected as $lists) {
                foreach ($lists as $statements) {
                    foreach ($this->runs($statements, $callsAt) as $run) {
                        array_push($errors, ...$this->judge($file, $run));
                    }
                }
            }
        }

        return $errors;
    }

    /**
     * @param list<Statement> $statements
     * @param array<int, Call> $callsAt The calls on a Slim app, by position.
     * @return list<Run> The runs of the apps that can be judged.
     */
    private function runs(array $statements, array $callsAt): array
    {
        /** @var list<array{app: string, adds: list<Add>}> $runs */
        $runs = [];
        $notJudged = [];
        // The apps given a reset anywhere in the list, in a run or not.
        $reset = [];
        // The app the statement before added to, when it was a plain one.
        $current = null;

        foreach ($statements as ['direct' => $direct, 'nested' => $nested, 'plain' => $plain]) {
            $app = null;
            $adds = [];
            foreach ([...$direct, ...$nested] as $index => $position) {
                if (!isset($callsAt[$position])) {
                    // Not a call on a Slim app, so the statement is not one app's alone.
                    $plain = false;
                    continue;
                }
                ['line' => $line, 'app' => $app, 'kind' => $kind] = $callsAt[$position];
                // Added to an app that cannot be told from the others in this list.
                if ($app === null) {
                    return [];
                }
                if ($kind === MiddlewareAddCollector::UNKNOWN || $index >= count($direct)) {
                    $notJudged[$app] = true;
                }
                if ($kind === MiddlewareAddCollector::RESET) {
                    $reset[$app] = true;
                }
                $adds[] = ['line' => $line, 'kind' => $kind];
            }

            // Plain, so every call in it is one of a chain on the same app.
            if (!$plain || $app === null) {
                $current = null;
                continue;
            }

            if ($app !== $current) {
                $runs[] = ['app' => $app, 'adds' => []];
                $current = $app;
            }
            array_push($runs[array_key_last($runs)]['adds'], ...$adds);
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
        ['app' => $app, 'adds' => $adds, 'reset' => $resetInList] = $run;
        $guard = null;
        $resets = [];
        $errorMiddlewareAfterGuard = false;

        foreach ($adds as $position => $add) {
            if ($add['kind'] === MiddlewareAddCollector::GUARD) {
                $guard = $position;
                $errorMiddlewareAfterGuard = false;
            } elseif ($add['kind'] === MiddlewareAddCollector::RESET) {
                $resets[] = $position;
            } elseif ($add['kind'] === MiddlewareAddCollector::ERROR) {
                $errorMiddlewareAfterGuard = true;
            }
        }

        if ($guard === null) {
            return [];
        }

        // Another reset after the guard does not keep one before it from running after the guard.
        $errors = [];
        foreach ($resets as $reset) {
            if ($reset > $guard) {
                continue;
            }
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
        if (!$resetInList && $errorMiddlewareAfterGuard) {
            $errors[] = $this->error(
                'crispercode.middlewareOrder.resetMissing',
                'Slim\Csrf\Guard is added without CrisperCode\Middleware\RequestResetMiddleware, so a'
                . ' long-running worker keeps its CSRF tokens from one request to the next. Add '
                . $app . '->add(RequestResetMiddleware::class) straight after it.',
                $file,
                $adds[$guard]['line']
            );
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
