<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Command;

use LiveUX\PageBuilderBundle\Auditor\PageAuditor;
use LiveUX\PageBuilderBundle\Contract\PageStorageInterface;
use LiveUX\PageBuilderBundle\Model\PageKey;
use LiveUX\PageBuilderBundle\Storage\DoctrineDbalStorage;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'liveux:page-builder:audit',
    description: 'Runs PageAuditor health & mistake checks across all stored PageBuilder pages.',
)]
final class AuditPagesCommand extends Command
{
    public function __construct(
        private readonly PageStorageInterface $storage,
        private readonly PageAuditor $auditor,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $pages = array_values(array_filter($this->storage->listPages(), static fn (PageKey $k): bool => !$k->isInternal()));
        if ($pages === []) {
            $io->info('No pages stored yet.');

            return Command::SUCCESS;
        }

        $hasErrors = false;
        foreach (array_chunk($pages, 50) as $batch) {
            $preloaded = $this->storage instanceof DoctrineDbalStorage ? $this->storage->loadMany($batch) : null;
            foreach ($batch as $pageKey) {
                $doc = $preloaded !== null ? ($preloaded[$pageKey->toString()] ?? null) : $this->storage->load($pageKey);
                if ($doc === null) {
                    continue;
                }
                $report = $this->auditor->audit($pageKey, $doc->draftBlocks);
                $io->section(sprintf('%s — Score: %d/100 (%d issues)', OutputFormatter::escape($pageKey->toString()), $report->score, count($report->issues)));
                foreach ($report->issues as $issue) {
                    $io->writeln(sprintf(
                        '  [%s] %s (%s)',
                        OutputFormatter::escape(strtoupper($issue->severity)),
                        OutputFormatter::escape($issue->message),
                        OutputFormatter::escape($issue->code),
                    ));
                }
                if ($report->hasErrors()) {
                    $hasErrors = true;
                }
            }
        }

        return $hasErrors ? Command::FAILURE : Command::SUCCESS;
    }
}
