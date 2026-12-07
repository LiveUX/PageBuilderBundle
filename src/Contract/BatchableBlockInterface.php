<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Contract;

use LiveUX\PageBuilderBundle\Model\BlockInstance;
use LiveUX\PageBuilderBundle\Model\PageKey;

/**
 * Prevents N+1 queries by preloading shared data for all instances of this block type on a page.
 */
interface BatchableBlockInterface extends BlockInterface
{
    /**
     * @param list<BlockInstance> $blocks
     *
     * @return array<string, mixed> Shared preloaded data passed into BlockContext::$preloadedData
     */
    public function preload(array $blocks, PageKey $pageKey): array;
}
