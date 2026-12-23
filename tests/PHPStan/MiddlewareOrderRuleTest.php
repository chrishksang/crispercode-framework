<?php

declare(strict_types=1);

namespace Tests\CrisperCode\PHPStan;

use CrisperCode\PHPStan\MiddlewareAddCollector;
use CrisperCode\PHPStan\MiddlewareOrderRule;
use CrisperCode\PHPStan\MiddlewareStatementCollector;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;

/**
 * @extends RuleTestCase<MiddlewareOrderRule>
 */
class MiddlewareOrderRuleTest extends RuleTestCase
{
    private const string TIP = 'See "Running under a long-running worker" in the crispercode/framework README.';

    protected function getRule(): Rule
    {
        return self::getContainer()->getByType(MiddlewareOrderRule::class);
    }

    protected function getCollectors(): array
    {
        return [
            self::getContainer()->getByType(MiddlewareAddCollector::class),
            self::getContainer()->getByType(MiddlewareStatementCollector::class),
        ];
    }

    /**
     * The rule and its collectors come from the file an app includes, so a mistake in it fails these tests.
     *
     * @return string[]
     */
    public static function getAdditionalConfigFiles(): array
    {
        return [...parent::getAdditionalConfigFiles(), __DIR__ . '/../../extension.neon'];
    }

    public function testExtensionRegistersTheRuleAndItsCollectors(): void
    {
        $container = self::getContainer();

        $this->assertContains(
            MiddlewareOrderRule::class,
            array_map(get_class(...), $container->getServicesByTag('phpstan.rules.rule'))
        );

        $collectors = array_map(get_class(...), $container->getServicesByTag('phpstan.collector'));
        $this->assertContains(MiddlewareAddCollector::class, $collectors);
        $this->assertContains(MiddlewareStatementCollector::class, $collectors);
    }

    public function testCorrectOrderAtTheTopLevelOfAFileIsAccepted(): void
    {
        $this->analyse([__DIR__ . '/data/top-level-correct.php'], []);
    }

    public function testGuardWithoutResetAtTheTopLevelOfAFile(): void
    {
        $this->analyse([__DIR__ . '/data/top-level-guard-without-reset.php'], [
            $this->resetMissing(20),
        ]);
    }

    public function testResetBeforeGuardAtTheTopLevelOfANamespacedFile(): void
    {
        $this->analyse([__DIR__ . '/data/top-level-reset-before-guard.php'], [
            $this->resetAfterGuard(15),
        ]);
    }

    public function testFunctionsMethodsAndClosuresAreEachAScope(): void
    {
        $this->analyse([__DIR__ . '/data/scopes.php'], [
            $this->resetAfterGuard(16),
            $this->resetAfterGuard(46, '$slim'),
            $this->resetAfterGuard(53, '$this->app'),
            $this->resetAfterGuard(67),
            $this->resetAfterGuard(74),
        ]);
    }

    public function testResetOutsideTheErrorMiddlewareIsReportedOnlyWhereNothingFollowsTheAdds(): void
    {
        $this->analyse([__DIR__ . '/data/error-middleware.php'], [
            $this->resetOutsideErrorMiddleware(28, 'CrisperCode\Middleware\ErrorMiddleware'),
            $this->resetOutsideErrorMiddleware(35, 'Slim\Middleware\ErrorMiddleware'),
            $this->resetOutsideErrorMiddleware(42, 'CrisperCode\Middleware\ErrorMiddleware'),
            $this->resetAfterGuard(42),
            $this->resetOutsideErrorMiddleware(52, 'CrisperCode\Middleware\ErrorMiddleware'),
            $this->resetOutsideErrorMiddleware(61, 'CrisperCode\Middleware\ErrorMiddleware'),
        ]);
    }

    public function testGuardWithoutResetIsReportedOnlyWhereNothingButPlainAddsStandsBeforeTheErrorMiddleware(): void
    {
        $this->analyse([__DIR__ . '/data/guard-without-reset.php'], [
            $this->resetMissing(27),
            $this->resetMissing(34),
            $this->resetMissing(42),
            $this->resetMissing(49),
        ]);
    }

    public function testAnAppVariableAssignedAgainIsAnotherApp(): void
    {
        $this->analyse([__DIR__ . '/data/reassigned.php'], [
            $this->resetAfterGuard(17),
        ]);
    }

    /**
     * PHPStan analyses a trait's code as part of each class using it, and hands a collector that class's
     * file with positions in the trait's file, which the class's own calls may share.
     */
    public function testCallsInATraitAreNotTakenForCallsOfTheClassUsingIt(): void
    {
        $trait = __DIR__ . '/Fixture/WiresTheStack.php';
        $class = __DIR__ . '/data/trait-consumer.php';

        foreach (['add(RequestResetMiddleware::class)', 'add(Guard::class)'] as $call) {
            $this->assertSame(
                strpos((string) file_get_contents($trait), $call),
                strpos((string) file_get_contents($class), $call),
                'The fixtures no longer have their calls at the same positions, so this test proves nothing.'
            );
        }

        $this->analyse([$trait, $class], []);
    }

    public function testReceiversThatAreNotCertainlyASlimAppAreIgnored(): void
    {
        $this->analyse([__DIR__ . '/data/not-an-app.php'], []);
    }

    public function testDynamicWiringIsNotJudged(): void
    {
        $this->analyse([__DIR__ . '/data/dynamic.php'], []);
    }

    public function testTwoAppsInOneScopeAreJudgedSeparately(): void
    {
        $this->analyse([__DIR__ . '/data/two-apps.php'], [
            $this->resetAfterGuard(27, '$api'),
        ]);
    }

    public function testStringsInstancesSubclassesAndChainsAreRecognised(): void
    {
        $this->analyse([__DIR__ . '/data/argument-shapes.php'], [
            $this->resetAfterGuard(18),
            $this->resetAfterGuard(25),
            $this->resetAfterGuard(32),
            $this->resetAfterGuard(39),
            $this->resetAfterGuard(46),
            $this->resetAfterGuard(75),
            $this->resetAfterGuard(94, '$this->app'),
            $this->resetAfterGuard(100, '$this->app'),
            $this->resetAfterGuard(107),
        ]);
    }

    public function testFilesAreJudgedIndependentlyWhenAnalysedTogether(): void
    {
        $this->analyse([
            __DIR__ . '/data/top-level-correct.php',
            __DIR__ . '/data/top-level-reset-before-guard.php',
        ], [
            $this->resetAfterGuard(15),
        ]);
    }

    /**
     * @return array{string, int, string}
     */
    private function resetAfterGuard(int $line, string $app = '$app'): array
    {
        return [
            'CrisperCode\Middleware\RequestResetMiddleware is added before Slim\Csrf\Guard, so it runs after the'
            . ' guard and throws. Move it straight after ' . $app . '->add(Guard::class).',
            $line,
            self::TIP,
        ];
    }

    /**
     * @return array{string, int, string}
     */
    private function resetOutsideErrorMiddleware(int $line, string $errorMiddleware): array
    {
        return [
            'CrisperCode\Middleware\RequestResetMiddleware is added after ' . $errorMiddleware . ', so it runs'
            . ' outside the error middleware. Add the error middleware after it.',
            $line,
            self::TIP,
        ];
    }

    /**
     * @return array{string, int, string}
     */
    private function resetMissing(int $line, string $app = '$app'): array
    {
        return [
            'Slim\Csrf\Guard is added without CrisperCode\Middleware\RequestResetMiddleware, so a long-running'
            . ' worker keeps its CSRF tokens from one request to the next. Add '
            . $app . '->add(RequestResetMiddleware::class) straight after it.',
            $line,
            self::TIP,
        ];
    }
}
