<?php

declare(strict_types=1);

namespace Tests\CrisperCode\Console\Command;

use CrisperCode\Console\Command\WorkCommand;
use CrisperCode\Queue\JobHandlerInterface;
use CrisperCode\Queue\QueueBackendInterface;
use CrisperCode\Queue\QueueJobData;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Tests\CrisperCode\Fixtures\RecordingLogger;

class WorkCommandTest extends TestCase
{
    /**
     * @return array<string, array{int, int, int, int}>
     */
    public static function idleSleepCases(): array
    {
        return [
            'first empty poll' => [3, 10, 1, 3],
            'still brisk at the threshold' => [3, 10, 5, 3],
            'first backoff step doubles' => [3, 10, 6, 6],
            'second step reaches the cap' => [3, 10, 7, 10],
            'stays at the cap' => [3, 10, 500, 10],
            'still capped after a weekend' => [3, 10, 100000, 10],
            'max below base never speeds up' => [5, 1, 99, 5],
            'equal base and max never backs off' => [3, 3, 99, 3],
            'zero sleep stays zero' => [0, 10, 99, 0],
        ];
    }

    #[DataProvider('idleSleepCases')]
    public function testIdleSleepBacksOffAfterAnUnbrokenRunOfEmptyPolls(
        int $sleep,
        int $maxSleep,
        int $consecutiveEmptyPolls,
        int $expected
    ): void {
        $this->assertSame(
            $expected,
            WorkCommand::idleSleepSeconds($sleep, $maxSleep, $consecutiveEmptyPolls)
        );
    }

    public function testIdleSleepNeverExceedsTheCap(): void
    {
        for ($polls = 1; $polls <= 200; $polls++) {
            $this->assertLessThanOrEqual(10, WorkCommand::idleSleepSeconds(3, 10, $polls));
            $this->assertGreaterThanOrEqual(3, WorkCommand::idleSleepSeconds(3, 10, $polls));
        }
    }

    public function testOnceExitsWhenTheQueueIsEmpty(): void
    {
        $backend = $this->createMock(QueueBackendInterface::class);
        $backend->expects($this->once())->method('claim')->with('default', 60)->willReturn(null);

        $command = new WorkCommand(
            $backend,
            new RecordingLogger(),
            $this->createMock(ContainerInterface::class)
        );
        $tester = new CommandTester($command);

        $this->assertSame('queue:work', $command->getName());
        $this->assertSame(Command::SUCCESS, $tester->execute(['--once' => true, '--sleep' => 0, '--max-sleep' => 0]));
        $this->assertStringContainsString('No jobs available. Exiting.', $tester->getDisplay());
    }

    public function testOnceRunsASingleJobFromTheGivenQueue(): void
    {
        $handler = new class implements JobHandlerInterface {
            /** @var list<array<string, mixed>> */
            public array $handled = [];

            public function handle(array $payload): void
            {
                $this->handled[] = $payload;
            }
        };

        $job = new QueueJobData('7', 'mail', $handler::class, ['note' => 7], 1, 3);
        $backend = $this->createMock(QueueBackendInterface::class);
        $backend->expects($this->once())->method('claim')->with('mail', 90)->willReturn($job);
        $backend->expects($this->once())->method('complete')->with($job)->willReturn(true);
        $backend->expects($this->never())->method('fail');

        $container = $this->createMock(ContainerInterface::class);
        $container->method('has')->with($handler::class)->willReturn(true);
        $container->method('get')->with($handler::class)->willReturn($handler);

        $tester = new CommandTester(new WorkCommand($backend, new RecordingLogger(), $container));

        $this->assertSame(Command::SUCCESS, $tester->execute(['queue' => 'mail', '--once' => true, '--timeout' => 90]));
        $this->assertSame([['note' => 7]], $handler->handled);
        $this->assertStringContainsString('Processing job 7', $tester->getDisplay());
        $this->assertStringContainsString('Job 7 completed', $tester->getDisplay());
    }

    /**
     * @return array<string, array{\Throwable}>
     */
    public static function handlerFailures(): array
    {
        return [
            'exception' => [new \RuntimeException('broken')],
            'error' => [new \TypeError('broken')],
        ];
    }

    #[DataProvider('handlerFailures')]
    public function testAJobWhoseHandlerThrowsIsFailedAndTheWorkerSurvives(\Throwable $failure): void
    {
        $handler = new class ($failure) implements JobHandlerInterface {
            public function __construct(private \Throwable $failure)
            {
            }

            public function handle(array $payload): void
            {
                throw $this->failure;
            }
        };

        $backend = $this->createMock(QueueBackendInterface::class);
        $job = new QueueJobData('7', 'default', $handler::class, [], 1, 3);
        $backend->method('claim')->willReturn($job);
        $backend->expects($this->once())->method('fail')->with($job, 'broken')->willReturn(true);
        $backend->expects($this->never())->method('complete');

        $container = $this->createMock(ContainerInterface::class);
        $container->method('has')->willReturn(true);
        $container->method('get')->willReturn($handler);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with('Job failed', [
            'job_id' => '7',
            'handler' => $handler::class,
            'error' => 'broken',
            'attempts' => 1,
        ]);

        $tester = new CommandTester(new WorkCommand($backend, $logger, $container));

        $this->assertSame(Command::SUCCESS, $tester->execute(['--once' => true]));
        $this->assertStringContainsString('Job 7 failed: broken', $tester->getDisplay());
    }

    /**
     * @param array<string, string> $errorContext
     */
    #[DataProvider('lostJobs')]
    public function testAJobThisWorkerNoLongerHoldsIsOnlyWarnedAbout(?\Throwable $failure, array $errorContext): void
    {
        $handler = new class ($failure) implements JobHandlerInterface {
            public function __construct(private ?\Throwable $failure)
            {
            }

            public function handle(array $payload): void
            {
                if ($payload['lost'] && $this->failure !== null) {
                    throw $this->failure;
                }
            }
        };

        $lost = new QueueJobData('7', 'default', $handler::class, ['lost' => true], 1, 3);
        $next = new QueueJobData('8', 'default', $handler::class, ['lost' => false], 1, 3);

        $backend = $this->createMock(QueueBackendInterface::class);
        $backend->method('complete')->willReturnCallback(static fn (QueueJobData $job): bool => $job === $next);
        $backend->expects($this->exactly($failure === null ? 0 : 1))->method('fail')->willReturn(false);

        $container = $this->createMock(ContainerInterface::class);
        $container->method('has')->willReturn(true);
        $container->method('get')->willReturn($handler);

        $logger = new RecordingLogger();
        $command = new WorkCommand($backend, $logger, $container);
        $jobs = [$lost, $next];
        $backend->method('claim')->willReturnCallback(static function () use (&$jobs, $command): ?QueueJobData {
            if ($jobs === []) {
                $command->signalHandler(15);
            }

            return array_shift($jobs);
        });

        $tester = new CommandTester($command);

        $this->assertSame(Command::SUCCESS, $tester->execute(['--sleep' => 0, '--max-sleep' => 0]));
        $this->assertSame([
            [
                'level' => 'warning',
                'message' => 'Job no longer held by this worker',
                'context' => ['job_id' => '7', 'handler' => $handler::class, 'attempts' => 1] + $errorContext,
            ],
            [
                'level' => 'info',
                'message' => 'Job completed',
                'context' => ['job_id' => '8', 'handler' => $handler::class],
            ],
        ], array_slice($logger->records, 0, 2));
        $this->assertStringNotContainsString('Job 7 completed', $tester->getDisplay());
        $this->assertStringNotContainsString('Job 7 failed', $tester->getDisplay());
    }

    /**
     * @return array<string, array{?\Throwable, array<string, string>}>
     */
    public static function lostJobs(): array
    {
        return [
            'handler succeeded' => [null, []],
            'handler failed' => [new \RuntimeException('broken'), ['error' => 'broken']],
        ];
    }
}
