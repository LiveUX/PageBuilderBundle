<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Command;

use LiveUX\PageBuilderBundle\Service\PageManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'liveux:page-builder:publish-scheduled',
    description: 'Promotes due scheduled page versions to published (run every minute via cron / Scheduler).',
)]
final class PublishScheduledCommand extends Command
{
    public function __construct(
        private readonly PageManager $pageManager,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $published = $this->pageManager->publishDueSchedules();

        if ($published === []) {
            $io->writeln('No scheduled pages are due.');

            return Command::SUCCESS;
        }

        $io->success(sprintf('Published %d scheduled page(s): %s', count($published), implode(', ', array_map(static fn ($k): string => $k->toString(), $published))));

        return Command::SUCCESS;
    }
}
