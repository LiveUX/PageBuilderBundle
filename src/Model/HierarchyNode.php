<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Model;

final readonly class HierarchyNode
{
    /**
     * @param array<string, mixed> $meta
     */
    public function __construct(
        public string $id,
        public ?string $parentId,
        public string $title,
        public string $subtitle = '',
        public ?string $imageUrl = null,
        public ?string $badge = null,
        public bool $visible = true,
        public int $position = 0,
        public int $childrenCount = 0,
        public ?string $editUrl = null,
        public array $meta = [],
    ) {
    }
}
