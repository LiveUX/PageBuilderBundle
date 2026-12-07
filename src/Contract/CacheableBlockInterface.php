<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Contract;

use LiveUX\PageBuilderBundle\Model\BlockContext;

interface CacheableBlockInterface extends BlockInterface
{
    public function isCacheable(BlockContext $context): bool;

    public function getCacheTtl(BlockContext $context): ?int;

    /**
     * @return list<string>
     */
    public function getCacheTags(BlockContext $context): array;
}
