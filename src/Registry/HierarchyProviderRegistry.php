<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Registry;

use InvalidArgumentException;
use LiveUX\PageBuilderBundle\Contract\HierarchyProviderInterface;
use Psr\Container\ContainerInterface;

final class HierarchyProviderRegistry
{
    /**
     * @param array<string, array{alias: string, label: string, supportsReparenting: bool, supportsCoverEdit: bool}> $metadataMap
     */
    public function __construct(
        private readonly ContainerInterface $locator,
        private readonly array $metadataMap,
    ) {
    }

    public function has(string $alias): bool
    {
        return isset($this->metadataMap[$alias]) && $this->locator->has($alias);
    }

    public function get(string $alias): HierarchyProviderInterface
    {
        if (!$this->has($alias)) {
            throw new InvalidArgumentException(sprintf('Hierarchy provider "%s" is not registered.', $alias));
        }

        $provider = $this->locator->get($alias);
        if (!$provider instanceof HierarchyProviderInterface) {
            throw new InvalidArgumentException(sprintf('Hierarchy provider "%s" must implement HierarchyProviderInterface.', $alias));
        }

        return $provider;
    }

    /**
     * @return array{alias: string, label: string, supportsReparenting: bool, supportsCoverEdit: bool}|null
     */
    public function getMetadata(string $alias): ?array
    {
        return $this->metadataMap[$alias] ?? null;
    }

    /**
     * @return array<string, array{alias: string, label: string, supportsReparenting: bool, supportsCoverEdit: bool}>
     */
    public function allMetadata(): array
    {
        return $this->metadataMap;
    }
}
