<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Registry;

use LiveUX\PageBuilderBundle\Block\BlockMetadata;
use LiveUX\PageBuilderBundle\Contract\BlockInterface;
use LiveUX\PageBuilderBundle\Exception\BlockNotFoundException;
use Psr\Container\ContainerInterface;

final class BlockRegistry
{
    /** @var array<string, BlockMetadata> */
    private array $metadataCache = [];

    /** @var ?list<BlockMetadata> */
    private ?array $cachedAllMetadata = null;

    /** @var ?array<string, list<BlockMetadata>> */
    private ?array $cachedGroupedMetadata = null;

    /**
     * @param array<string, array<string, mixed>> $metadataMap
     */
    public function __construct(
        private readonly ContainerInterface $locator,
        private readonly array $metadataMap,
    ) {
    }

    public function has(string $type): bool
    {
        return isset($this->metadataMap[$type]) && $this->locator->has($type);
    }

    public function get(string $type): BlockInterface
    {
        if (!$this->has($type)) {
            throw new BlockNotFoundException($type);
        }

        $block = $this->locator->get($type);
        if (!$block instanceof BlockInterface) {
            throw new BlockNotFoundException($type);
        }

        return $block;
    }

    public function getMetadata(string $type): ?BlockMetadata
    {
        if (isset($this->metadataCache[$type])) {
            return $this->metadataCache[$type];
        }

        $raw = $this->metadataMap[$type] ?? null;
        if (!is_array($raw)) {
            return null;
        }

        return $this->metadataCache[$type] = new BlockMetadata(
            type: (string) ($raw['type'] ?? $type),
            label: (string) ($raw['label'] ?? $type),
            group: (string) ($raw['group'] ?? 'General'),
            description: (string) ($raw['description'] ?? ''),
            icon: (string) ($raw['icon'] ?? 'layout-grid'),
            priority: (int) ($raw['priority'] ?? 0),
            schemaVersion: (int) ($raw['schemaVersion'] ?? 1),
            allowInSlots: (bool) ($raw['allowInSlots'] ?? true),
        );
    }

    /**
     * @return list<BlockMetadata>
     */
    public function allMetadata(): array
    {
        if ($this->cachedAllMetadata !== null) {
            return $this->cachedAllMetadata;
        }

        $list = [];
        foreach (array_keys($this->metadataMap) as $type) {
            $meta = $this->getMetadata($type);
            if ($meta !== null) {
                $list[] = $meta;
            }
        }

        usort($list, static fn (BlockMetadata $a, BlockMetadata $b): int => $b->priority <=> $a->priority ?: strcmp($a->label, $b->label));
        $this->cachedAllMetadata = $list;

        return $list;
    }

    /**
     * @return array<string, list<BlockMetadata>>
     */
    public function groupedMetadata(): array
    {
        if ($this->cachedGroupedMetadata !== null) {
            return $this->cachedGroupedMetadata;
        }

        $grouped = [];
        foreach ($this->allMetadata() as $meta) {
            $grouped[$meta->group][] = $meta;
        }

        return $this->cachedGroupedMetadata = $grouped;
    }
}
