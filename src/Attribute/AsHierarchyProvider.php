<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Attribute;

use Attribute;

#[Attribute(Attribute::TARGET_CLASS)]
final readonly class AsHierarchyProvider
{
    public function __construct(
        public string $alias,
        public string $label = '',
        public bool $supportsReparenting = false,
        public bool $supportsCoverEdit = false,
    ) {
    }
}
