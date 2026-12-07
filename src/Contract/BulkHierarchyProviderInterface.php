<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Contract;

/**
 * Optional interface for HierarchyProviderInterface implementations that support
 * single-query / single-transaction bulk visibility updates without N×flush overhead.
 */
interface BulkHierarchyProviderInterface extends HierarchyProviderInterface
{
    /**
     * @param list<string> $nodeIds
     */
    public function bulkToggleVisibility(array $nodeIds, bool $visible): void;
}
