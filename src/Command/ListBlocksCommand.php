<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Command;

use LiveUX\PageBuilderBundle\Registry\BlockRegistry;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'liveux:page-builder:blocks',
    description: 'Lists all registered #[AsPageBlock] blocks with group, schema version, and slot eligibility.',
)]
final class ListBlocksCommand extends Command
{
    public function __construct(
        private readonly BlockRegistry $blockRegistry,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $rows = [];
        foreach ($this->blockRegistry->allMetadata() as $meta) {
            $rows[] = [
                $meta->type,
                $meta->label,
                $meta->group,
                'v' . $meta->schemaVersion,
                $meta->allowInSlots ? 'Yes' : 'No',
            ];
        }

        $io->table(['Type', 'Label', 'Group', 'Schema', 'Allow In Slots'], $rows);

        return Command::SUCCESS;
    }
}
