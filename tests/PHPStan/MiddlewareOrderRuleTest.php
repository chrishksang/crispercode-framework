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

    public function testResetOutsideTheErrorMiddlewareIsNotReported(): void
    {
        $this->analyse([__DIR__ . '/data/reset-outside-error-middleware.php'], [
            $this->resetAfterGuard(72),
        ]);
        $this->analyse([__DIR__ . '/data/top-level-reset-outside-error-middleware.php'], []);
        $this->analyse([__DIR__ . '/data/included-reset-outside-error-middleware.php'], []);
    }

    public function testPolicyMiddlewareAddedAfterTheErrorMiddlewareChangesNothing(): void
    {
        $this->analyse([__DIR__ . '/data/policy-outside-error-middleware.php'], [
            $this->resetMissing(26),
            $this->resetMissing(34),
            $this->resetMissing(42),
        ]);
    }

    public function testGuardWithoutResetIsReportedOnlyWhereNothingButPlainAddsStandsBeforeTheErrorMiddleware(): void
    {
        $this->analyse([__DIR__ . '/data/guard-without-reset.php'], [
            $this->resetMissing(32),
            $this->resetMissing(39),
            $this->resetMissing(47),
            $this->resetMissing(53),
            $this->resetMissing(60),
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
            $this->resetMissing(37, '$site'),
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
            $this->resetAfterGuard(67),
            $this->resetAfterGuard(76),
            $this->resetAfterGuard(95, '$this->app'),
            $this->resetAfterGuard(101, '$this->app'),
            $this->resetAfterGuard(108),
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
