<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Contract;

use LiveUX\PageBuilderBundle\Model\BlockContext;

interface VisibilityRuleInterface
{
    public function isVisible(BlockContext $context): bool;
}
