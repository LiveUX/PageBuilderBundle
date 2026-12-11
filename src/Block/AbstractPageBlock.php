<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Block;

use LiveUX\PageBuilderBundle\Contract\BlockInterface;
use LiveUX\PageBuilderBundle\Model\BlockContext;

abstract class AbstractPageBlock implements BlockInterface
{
    /** @var array<class-string, bool> */
    private static array $overridesDefaultData = [];

    public function getDefaultData(): array
    {
        return $this->getSchema()->getDefaults();
    }

    public function resolve(BlockContext $context): array
    {
        $schema = $this->getSchema();
        $class = static::class;
        $hasCustomDefaults = self::$overridesDefaultData[$class]
            ??= (new \ReflectionMethod($this, 'getDefaultData'))->getDeclaringClass()->getName() !== self::class;

        $input = $hasCustomDefaults
            ? array_merge($this->getDefaultData(), $context->block->data)
            : $context->block->data;

        return $schema->sanitizeData($input);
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
