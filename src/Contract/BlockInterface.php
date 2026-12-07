<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Contract;

use LiveUX\PageBuilderBundle\Model\BlockContext;
use LiveUX\PageBuilderBundle\Schema\BlockSchema;

interface BlockInterface
{
    public function getSchema(): BlockSchema;

    /**
     * @return array<string, mixed>
     */
    public function getDefaultData(): array;

    /**
     * Resolves view variables passed to the Twig template.
     *
     * @return array<string, mixed>
     */
    public function resolve(BlockContext $context): array;

    /**
     * Return false to gracefully hide this block on storefront (e.g., when a referenced entity was deleted).
     *
     * @param array<string, mixed> $resolvedData
     */
    public function shouldRender(BlockContext $context, array $resolvedData): bool;

    public function getTemplate(BlockContext $context): ?string;

    public function getSettingsTemplate(): ?string;
}
