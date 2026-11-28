<?php

declare(strict_types=1);

namespace CrisperCode\Sentry\Console;

use CrisperCode\Sentry\SentryConfig;
use Sentry\EventId;
use Sentry\Severity;
use Sentry\State\HubInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Shows what this host reports to Sentry and, with --send, whether it can
 * reach it. A missing DSN or blocked egress otherwise looks like "no errors".
 */
#[AsCommand(
    name: 'sentry:test',
    description: 'Report the resolved Sentry configuration, and optionally send a test event'
)]
class SentryTestCommand extends Command
{
    /**
     * @param ?string $release what the app passed to SentrySetup::init()
     * @param ?string $name    overrides the command name
     */
    public function __construct(
        private readonly SentryConfig $config,
        private readonly HubInterface $hub,
        private readonly string $environment,
        private readonly ?string $release,
        ?string $name = null,
    ) {
        parent::__construct($name);
    }

    protected function configure(): void
    {
        $this->addOption(
            'send',
            null,
            InputOption::VALUE_NONE,
            'Actually send a test event and report whether Sentry accepted it'
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $this->report($io);

        if ($input->getOption('send') !== true) {
            return Command::SUCCESS;
        }

        return $this->send($io);
    }

    private function report(SymfonyStyle $io): void
    {
        if (!$this->config->enabled()) {
            $io->writeln('Sentry is <comment>not configured</comment> on this host (SENTRY_DSN is unset).');

            return;
        }

        $io->writeln('Sentry is <info>configured</info>:');
        // The project, never the DSN: this output gets pasted around.
        $io->writeln(sprintf('  %-14s %s', 'project', $this->config->describeDsn() ?? '<error>unparseable DSN</error>'));
        $io->writeln(sprintf('  %-14s %s', 'environment', $this->environment));
        $io->writeln(sprintf('  %-14s %s', 'release', $this->release ?? '(none - untagged build)'));
        $io->writeln(sprintf('  %-14s %s', 'traces rate', (string) $this->config->tracesSampleRate));
        $io->writeln(sprintf('  %-14s %s', 'logs', $this->config->enableLogs ? 'on' : 'off'));
    }

    private function send(SymfonyStyle $io): int
    {
        if (!$this->config->enabled()) {
            $io->writeln('');
            $io->writeln('<error>Nothing to send to: SENTRY_DSN is unset.</error>');

            return Command::FAILURE;
        }

        $io->writeln('');

        $eventId = $this->hub->captureMessage(
            sprintf('%s - test event from %s', (string) $this->getName(), $this->environment),
            Severity::info()
        );

        // Bounded by the SDK's own HTTP timeouts, so blocked egress fails rather than hangs.
        $this->hub->getClient()?->flush();

        if (!$eventId instanceof EventId) {
            $io->writeln('<error>The test event was not accepted. Sentry is configured but unreachable.</error>');

            return Command::FAILURE;
        }

        $io->writeln(sprintf('<info>Sentry accepted the test event:</info> %s', (string) $eventId));

        return Command::SUCCESS;
    }
}
