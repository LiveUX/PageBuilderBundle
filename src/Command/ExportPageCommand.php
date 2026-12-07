<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Command;

use LiveUX\PageBuilderBundle\Contract\PageStorageInterface;
use LiveUX\PageBuilderBundle\Model\PageKey;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'liveux:page-builder:export',
    description: 'Exports a PageBuilder page document as JSON to stdout.',
)]
final class ExportPageCommand extends Command
{
    public function __construct(
        private readonly PageStorageInterface $storage,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('pageKey', InputArgument::REQUIRED, 'Page key (e.g. home::tr::standart::default or home)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $key = PageKey::fromString((string) $input->getArgument('pageKey'));
        $doc = $this->storage->load($key);
        if ($doc === null) {
            $output->writeln(sprintf('<error>Page "%s" not found.</error>', $key->toString()));

            return Command::FAILURE;
        }

        $output->writeln(json_encode($doc->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        return Command::SUCCESS;
    }
}
