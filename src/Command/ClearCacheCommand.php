<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Command;

use LiveUX\PageBuilderBundle\Service\PageBuilderCacheInvalidator;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'liveux:page-builder:cache:clear',
    description: 'Invalidates cached PageBuilder block fragments (all blocks, or only specific tags).',
)]
final class ClearCacheCommand extends Command
{
    public function __construct(
        private readonly PageBuilderCacheInvalidator $invalidator,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('tag', 't', InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Only invalidate these cache tags (repeatable)', []);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        if (!$this->invalidator->supportsTags()) {
            $io->warning('The configured cache pool is not tag-aware. Set "liveux_page_builder.cache_pool" to a pool with "tags: true", or clear the whole pool with cache:pool:clear.');

            return Command::FAILURE;
        }

        /** @var list<string> $tags */
        $tags = (array) $input->getOption('tag');
        $targets = $tags !== [] ? $tags : [PageBuilderCacheInvalidator::TAG_ALL_BLOCKS];

        if (!$this->invalidator->invalidateTags($targets)) {
            $io->error('No valid tags were invalidated.');

            return Command::FAILURE;
        }

        $io->success(sprintf('Invalidated PageBuilder fragments tagged: %s', implode(', ', $targets)));

        return Command::SUCCESS;
    }
}
