<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Contract;

use LiveUX\PageBuilderBundle\Model\BlockInstance;

/**
 * Implemented by container blocks (such as ColumnsBlock) to declare
 * which named slots are active for a given block instance.
 */
interface SlotContainerInterface
{
    /**
     * Returns an ordered map of slot keys to human-readable labels.
     *
     * Example: ['left' => 'Column 1 (Left)', 'right' => 'Column 2 (Right)'].
     *
     * @return array<string, string>
     */
    public function getSlotDefinitions(BlockInstance $block): array;
}
