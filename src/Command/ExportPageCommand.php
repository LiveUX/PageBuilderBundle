<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Command;

use LiveUX\PageBuilderBundle\Contract\PageStorageInterface;
use LiveUX\PageBuilderBundle\Model\PageKey;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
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
        $errOutput = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        $rawKey = trim((string) $input->getArgument('pageKey'));
        $codePart = trim(explode('::', $rawKey)[0]);
        if (str_starts_with(strtolower($codePart), '__pb_')) {
            $errOutput->writeln('<error>Cannot export a reserved internal PageBuilder key.</error>');

            return Command::FAILURE;
        }
        if ($rawKey === '' || PageKey::sanitizeSegment($codePart, '', 64) === '') {
            $errOutput->writeln(sprintf('<error>Invalid page key "%s".</error>', \Symfony\Component\Console\Formatter\OutputFormatter::escape($rawKey)));

            return Command::FAILURE;
        }

        $key = PageKey::fromString($rawKey);
        if ($key->isInternal()) {
            $errOutput->writeln('<error>Cannot export a reserved internal PageBuilder key.</error>');

            return Command::FAILURE;
        }
        $doc = $this->storage->load($key);
        if ($doc === null) {
            $errOutput->writeln(sprintf('<error>Page "%s" not found.</error>', $key->toString()));

            return Command::FAILURE;
        }

        $output->writeln(
            json_encode($doc->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR),
            OutputInterface::OUTPUT_RAW,
        );

        return Command::SUCCESS;
    }
}
