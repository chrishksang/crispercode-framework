<?php

declare(strict_types=1);

namespace CrisperCode\Sentry\Console;

use CrisperCode\Sentry\SentryConfig;
use Sentry\CheckInStatus;
use Sentry\MonitorConfig;
use Sentry\State\HubInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * One Sentry cron check-in, for a shell script whose outcome is only known
 * after its PHP step has exited. Prints the check-in id on stdout.
 *
 * Bad arguments fail; an unconfigured or unreachable Sentry does not, so
 * monitoring can never be what fails the job it watches.
 */
#[AsCommand(
    name: 'sentry:checkin',
    description: 'Send a Sentry cron check-in for one of the scheduled jobs'
)]
class SentryCheckInCommand extends Command
{
    private const string STATUS_IN_PROGRESS = 'in_progress';
    private const string STATUS_OK = 'ok';
    private const string STATUS_ERROR = 'error';

    /**
     * @param array<string, MonitorConfig> $monitors monitor slug => its schedule
     * @param ?string                      $name     overrides the command name
     */
    public function __construct(
        private readonly SentryConfig $config,
        private readonly HubInterface $hub,
        private readonly array $monitors,
        ?string $name = null,
    ) {
        parent::__construct($name);
    }

    protected function configure(): void
    {
        $this
            ->addArgument('slug', InputArgument::REQUIRED, 'Monitor slug')
            ->addOption('status', null, InputOption::VALUE_REQUIRED, 'in_progress, ok or error')
            ->addOption('check-in-id', null, InputOption::VALUE_REQUIRED, 'Id returned by the in_progress check-in')
            ->addOption('duration', null, InputOption::VALUE_REQUIRED, 'Run duration in seconds');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        // Diagnostics go to stderr: stdout carries only the id, for $(...) capture.
        $errors = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;

        $slug = (string) $input->getArgument('slug');
        if (!isset($this->monitors[$slug])) {
            $known = implode(', ', array_keys($this->monitors));
            $errors->writeln("<error>Unknown monitor '{$slug}'. Known: {$known}</error>");

            return Command::FAILURE;
        }

        $status = $this->status((string) $input->getOption('status'));
        if (!$status instanceof CheckInStatus) {
            $errors->writeln('<error>--status must be in_progress, ok or error</error>');

            return Command::FAILURE;
        }

        if (!$this->config->enabled()) {
            $errors->writeln('Sentry is not configured on this host; no check-in sent.');

            return Command::SUCCESS;
        }

        $duration = $input->getOption('duration');
        $checkInId = $this->hub->captureCheckIn(
            $slug,
            $status,
            is_numeric($duration) ? (float) $duration : null,
            $this->monitors[$slug],
            $input->getOption('check-in-id') !== null ? (string) $input->getOption('check-in-id') : null
        );
        $this->hub->getClient()?->flush();

        if ($checkInId === null) {
            $errors->writeln('<comment>Sentry did not accept the check-in.</comment>');

            return Command::SUCCESS;
        }

        $output->writeln($checkInId);

        return Command::SUCCESS;
    }

    private function status(string $status): ?CheckInStatus
    {
        return match ($status) {
            self::STATUS_IN_PROGRESS => CheckInStatus::inProgress(),
            self::STATUS_OK => CheckInStatus::ok(),
            self::STATUS_ERROR => CheckInStatus::error(),
            default => null,
        };
    }
}
