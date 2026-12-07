<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Contract;

use LiveUX\PageBuilderBundle\Model\BlockContext;

interface TemplateResolverInterface
{
    public function resolveBlockTemplate(string $blockType, BlockContext $context): string;
}
