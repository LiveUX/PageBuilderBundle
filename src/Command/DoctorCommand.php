<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Command;

use LiveUX\PageBuilderBundle\Contract\ImageUrlResolverInterface;
use LiveUX\PageBuilderBundle\Contract\PageStorageInterface;
use LiveUX\PageBuilderBundle\Contract\TemplateResolverInterface;
use LiveUX\PageBuilderBundle\Model\PageKey;
use LiveUX\PageBuilderBundle\PageBuilderBundle;
use LiveUX\PageBuilderBundle\Registry\BlockRegistry;
use LiveUX\PageBuilderBundle\Registry\HierarchyProviderRegistry;
use LiveUX\PageBuilderBundle\Schedule\LocalDateTimeParser;
use LiveUX\PageBuilderBundle\Storage\DoctrineDbalStorage;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\TagAwareCacheInterface;

#[AsCommand(
    name: 'liveux:page-builder:doctor',
    description: 'Diagnoses LiveUX PageBuilderBundle configuration, storage, blocks, and optional bridges.',
)]
final class DoctorCommand extends Command
{
    public function __construct(
        private readonly PageStorageInterface $storage,
        private readonly BlockRegistry $blockRegistry,
        private readonly HierarchyProviderRegistry $hierarchyRegistry,
        private readonly TemplateResolverInterface $templateResolver,
        private readonly ImageUrlResolverInterface $imageResolver,
        private readonly ?CacheInterface $cache = null,
        private readonly ?LocalDateTimeParser $dates = null,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $io->title(sprintf('LiveUX PageBuilderBundle Doctor (v%s)', PageBuilderBundle::VERSION));

        $cacheStatus = $this->cache === null
            ? 'Disabled'
            : sprintf('%s (%s)', $this->cache::class, $this->cache instanceof TagAwareCacheInterface ? 'Tag-Aware' : 'Standard');

        $io->definitionList(
            ['Storage Adapter' => $this->storage::class],
            ['Template Resolver' => $this->templateResolver::class],
            ['Image URL Resolver' => $this->imageResolver::class],
            ['Fragment Cache' => $cacheStatus],
            ['Editor Timezone' => ($this->dates ?? new LocalDateTimeParser())->getTimezone()->getName() . ' (schedules & countdowns; set liveux_page_builder.timezone)'],
            ['Registered Blocks' => (string) count($this->blockRegistry->allMetadata())],
            ['Hierarchy Providers' => implode(', ', array_keys($this->hierarchyRegistry->allMetadata())) ?: 'none'],
            ['LiveUX FileManager Bridge' => interface_exists('LiveUX\\FileManagerBundle\\Usage\\AssetUsageCheckerInterface') ? 'Detected (Active)' : 'Not installed (Fallback mode)'],
            ['LiveUX MenuBuilder Bridge' => interface_exists('LiveUX\\MenuBuilderBundle\\Contract\\MenuSourceInterface') ? 'Detected (Active)' : 'Not installed (Optional)'],
        );

        $schemaErrors = $this->validateBlockSchemas();
        if ($schemaErrors !== []) {
            $io->error(sprintf('%d block schema(s) failed to build:', count($schemaErrors)));
            $io->listing($schemaErrors);

            return Command::FAILURE;
        }

        try {
            if ($this->storage instanceof DoctrineDbalStorage) {
                $this->storage->ensureSchema();
            }
            $pages = array_values(array_filter($this->storage->listPages(), static fn (PageKey $k): bool => !$k->isInternal()));
        } catch (\Throwable $e) {
            $io->error(sprintf('Storage health check failed: %s', $e->getMessage()));

            return Command::FAILURE;
        }

        $io->success(sprintf('Health check passed. All block schemas valid; %d stored page(s) discovered.', count($pages)));

        return Command::SUCCESS;
    }

    /**
     * Instantiates every registered block and builds its schema + defaults so broken
     * getSchema() implementations surface here instead of crashing the Studio editor.
     *
     * @return list<string>
     */
    private function validateBlockSchemas(): array
    {
        $errors = [];
        foreach ($this->blockRegistry->allMetadata() as $meta) {
            try {
                $block = $this->blockRegistry->get($meta->type);
                $block->getSchema()->toArray();
                $block->getDefaultData();
            } catch (\Throwable $e) {
                $errors[] = sprintf('%s: %s', $meta->type, $e->getMessage());
            }
        }

        return $errors;
    }
}
