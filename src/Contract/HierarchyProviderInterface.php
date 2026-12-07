<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Contract;

use LiveUX\PageBuilderBundle\Model\HierarchyBreadcrumb;
use LiveUX\PageBuilderBundle\Model\HierarchyNode;

interface HierarchyProviderInterface
{
    /**
     * @return list<HierarchyNode>
     */
    public function getNodes(?string $parentId): array;

    /**
     * @return list<HierarchyBreadcrumb>
     */
    public function getBreadcrumbs(?string $nodeId): array;

    /**
     * @param list<string> $orderedIds
     */
    public function reorder(?string $parentId, array $orderedIds): void;

    public function toggleVisibility(string $nodeId, bool $visible): void;

    public function updateCoverImage(string $nodeId, ?string $imagePath): void;

    public function moveNode(string $nodeId, ?string $newParentId, int $position): void;

    public function getCardTemplate(): ?string;
}
