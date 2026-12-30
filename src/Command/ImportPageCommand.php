<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Command;

use LiveUX\PageBuilderBundle\Auditor\PageAuditor;
use LiveUX\PageBuilderBundle\Contract\BlockUpgraderInterface;
use LiveUX\PageBuilderBundle\Contract\SlotContainerInterface;
use LiveUX\PageBuilderBundle\Model\BlockInstance;
use LiveUX\PageBuilderBundle\Model\PageKey;
use LiveUX\PageBuilderBundle\Registry\BlockRegistry;
use LiveUX\PageBuilderBundle\Service\PageManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'liveux:page-builder:import',
    description: 'Imports a PageBuilder JSON file into draft (and optionally publishes it).',
)]
final class ImportPageCommand extends Command
{
    public function __construct(
        private readonly PageManager $pageManager,
        private readonly ?PageAuditor $auditor = null,
        private readonly ?BlockRegistry $blockRegistry = null,
        private readonly bool $allowRawHtml = false,
        private readonly int $maxSlotDepth = 2,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('file', InputArgument::REQUIRED, 'Path to JSON file')
            ->addOption('key', null, InputOption::VALUE_REQUIRED, 'Target page key (overrides JSON "key"/"page"; required for raw block lists)')
            ->addOption('publish', null, InputOption::VALUE_NONE, 'Publish immediately after importing')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Publish even if critical audit errors are detected');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $file = (string) $input->getArgument('file');
        if (!is_file($file) || !is_readable($file)) {
            $io->error(sprintf('File "%s" not found or not readable.', $file));

            return Command::FAILURE;
        }

        $size = filesize($file);
        if ($size === false || $size > 2097152) {
            $io->error('Import file exceeds the 2 MB safety limit.');

            return Command::FAILURE;
        }

        // Strip a UTF-8 BOM (Windows Notepad / PowerShell default) so valid JSON is not rejected
        $raw = (string) file_get_contents($file);
        if (str_starts_with($raw, "\xEF\xBB\xBF")) {
            $raw = substr($raw, 3);
        }

        $decoded = json_decode($raw, true, 48);
        if (!is_array($decoded)) {
            $reason = json_last_error() !== JSON_ERROR_NONE
                ? json_last_error_msg()
                : 'expected a JSON object or array.';
            $io->error(sprintf('Invalid JSON file: %s', $reason));

            return Command::FAILURE;
        }

        $keyOption = $input->getOption('key');
        if (is_string($keyOption) && trim($keyOption) !== '') {
            $rawKey = trim($keyOption);
        } elseif (!array_is_list($decoded) && is_string($decoded['key'] ?? null) && trim($decoded['key']) !== '') {
            $rawKey = trim($decoded['key']);
        } elseif (!array_is_list($decoded) && is_string($decoded['page'] ?? null) && trim($decoded['page']) !== '') {
            $rawKey = trim($decoded['page']);
        } else {
            $io->error('Missing target page key. Provide a "key"/"page" field in the JSON or pass --key=<pageKey>.');

            return Command::FAILURE;
        }

        $codePart = trim(explode('::', $rawKey)[0]);
        if (str_starts_with(strtolower($codePart), '__pb_')) {
            $io->error('Cannot import directly into a reserved internal PageBuilder key.');

            return Command::FAILURE;
        }
        if (PageKey::sanitizeSegment($codePart, '', 64) === '') {
            $io->error(sprintf('Invalid page key "%s": code segment must contain alphanumeric ASCII characters.', $rawKey));

            return Command::FAILURE;
        }

        $key = PageKey::fromString($rawKey);
        if ($key->isInternal()) {
            $io->error('Cannot import directly into a reserved internal PageBuilder key.');

            return Command::FAILURE;
        }
        if (array_is_list($decoded)) {
            $rawBlocks = $decoded;
        } elseif (is_array($decoded['draftBlocks'] ?? null)) {
            $rawBlocks = $decoded['draftBlocks'];
        } elseif (is_array($decoded['blocks'] ?? null)) {
            $rawBlocks = $decoded['blocks'];
        } else {
            $io->error('Invalid JSON structure: expected a block list or page document with "draftBlocks" or "blocks".');

            return Command::FAILURE;
        }
        if (count($rawBlocks) > 500) {
            $io->error('Import file exceeds the 500 top-level block safety limit.');

            return Command::FAILURE;
        }
        $seenIds = [];
        $totalBlocks = 0;
        $blocks = [];
        foreach ($rawBlocks as $item) {
            if (!is_array($item) || $totalBlocks >= 1000) {
                continue;
            }
            $sanitized = $this->sanitizeBlockTree($item, $seenIds, $totalBlocks, 0);
            if ($sanitized !== null) {
                $blocks[] = $sanitized;
            }
        }

        $rawMeta = !array_is_list($decoded) && is_array($decoded['draftMeta'] ?? null)
            ? $decoded['draftMeta']
            : (!array_is_list($decoded) && is_array($decoded['meta'] ?? null) ? $decoded['meta'] : null);

        if ($input->getOption('publish') === true) {
            if ($this->auditor !== null && $input->getOption('force') !== true) {
                $report = $this->auditor->audit($key, $blocks);
                if ($report->hasErrors()) {
                    $io->error(sprintf('Import publish blocked: %d critical audit error(s) found (use --force to override).', $report->countBySeverity('error')));

                    return Command::FAILURE;
                }
            }
            $doc = $this->pageManager->publish($key, 'cli:import', 'CLI Import', $blocks, null, $rawMeta);
        } else {
            $doc = $this->pageManager->saveDraft($key, $blocks, null, 'cli:import', $rawMeta);
        }

        $io->success(sprintf('Imported %d blocks into "%s" (v%d).', count($blocks), $key->toString(), $doc->version));

        return Command::SUCCESS;
    }

    /**
     * @param array<string, mixed> $raw
     * @param array<string, true>  $seenIds
     */
    private function sanitizeBlockTree(array $raw, array &$seenIds, int &$totalBlocks, int $depth): ?BlockInstance
    {
        if ($totalBlocks >= 1000) {
            return null;
        }
        $rawSlots = is_array($raw['slots'] ?? null) ? $raw['slots'] : [];
        $raw['slots'] = [];
        $block = BlockInstance::fromArray($raw);

        if ($depth > 0 && $this->blockRegistry !== null && $this->blockRegistry->has($block->type)) {
            $meta = $this->blockRegistry->getMetadata($block->type);
            if ($meta !== null && !$meta->allowInSlots) {
                return null;
            }
        }

        ++$totalBlocks;
        $id = $block->id;
        if ($id === '' || preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id) !== 1 || isset($seenIds[$id])) {
            $id = 'blk_' . bin2hex(random_bytes(5));
        }
        $seenIds[$id] = true;

        $data = $block->data;
        $schemaVersion = $block->schemaVersion;
        $handler = null;
        if ($this->blockRegistry !== null && $this->blockRegistry->has($block->type)) {
            $handler = $this->blockRegistry->get($block->type);
            $meta = $this->blockRegistry->getMetadata($block->type);
            if ($handler instanceof BlockUpgraderInterface && $meta !== null && $schemaVersion < $meta->schemaVersion) {
                $data = $handler->upgrade($data, $schemaVersion);
                $schemaVersion = $meta->schemaVersion;
            }
            $data = $handler->getSchema()->sanitizeData($data);
        }
        if ($block->type === 'core.raw_html' && !$this->allowRawHtml) {
            $data['mode'] = 'sanitized';
        }

        $upgradedForSlots = new BlockInstance(
            id: $id,
            type: $block->type,
            schemaVersion: $schemaVersion,
            active: $block->active,
            data: $data,
            slots: [],
            style: $block->style,
            visibility: $block->visibility,
            schedule: $block->schedule,
            locked: $block->locked,
            globalRef: $block->globalRef,
            note: $block->note,
        );

        $slots = [];
        if ($depth < $this->maxSlotDepth && ($handler === null || $handler instanceof SlotContainerInterface)) {
            $allowedSlots = $handler instanceof SlotContainerInterface
                ? array_keys($handler->getSlotDefinitions($upgradedForSlots))
                : null;
            foreach (array_slice($rawSlots, 0, 10, true) as $slotName => $children) {
                if (!is_string($slotName) || !is_array($children) || preg_match('/^[a-zA-Z][a-zA-Z0-9_-]{0,39}$/', $slotName) !== 1) {
                    continue;
                }
                if ($allowedSlots !== null && !in_array($slotName, $allowedSlots, true)) {
                    continue;
                }
                $cleanChildren = [];
                foreach (array_slice($children, 0, 20) as $childRaw) {
                    if ($totalBlocks >= 1000) {
                        break;
                    }
                    if (!is_array($childRaw)) {
                        continue;
                    }
                    $sanitizedChild = $this->sanitizeBlockTree($childRaw, $seenIds, $totalBlocks, $depth + 1);
                    if ($sanitizedChild !== null) {
                        $cleanChildren[] = $sanitizedChild;
                    }
                }
                $slots[$slotName] = $cleanChildren;
            }
        }

        return new BlockInstance(
            id: $id,
            type: $block->type,
            schemaVersion: $schemaVersion,
            active: $block->active,
            data: $data,
            slots: $slots,
            style: $block->style,
            visibility: $block->visibility,
            schedule: $block->schedule,
            locked: $block->locked,
            globalRef: $block->globalRef,
            note: $block->note,
        );
    }
}
