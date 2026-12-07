<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Block;

use LiveUX\PageBuilderBundle\Contract\BlockInterface;
use LiveUX\PageBuilderBundle\Model\BlockContext;

abstract class AbstractPageBlock implements BlockInterface
{
    public function getDefaultData(): array
    {
        return $this->getSchema()->getDefaults();
    }

    public function resolve(BlockContext $context): array
    {
        return $this->getSchema()->sanitizeData(array_merge($this->getDefaultData(), $context->block->data));
    }

    public function shouldRender(BlockContext $context, array $resolvedData): bool
    {
        return true;
    }

    public function getTemplate(BlockContext $context): ?string
    {
        return null;
    }

    public function getSettingsTemplate(): ?string
    {
        return null;
    }
}
