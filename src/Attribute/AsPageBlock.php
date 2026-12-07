<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Attribute;

use Attribute;

#[Attribute(Attribute::TARGET_CLASS)]
final readonly class AsPageBlock
{
    public function __construct(
        public string $type,
        public string $label,
        public string $group = 'General',
        public string $description = '',
        public string $icon = 'layout-grid',
        public int $priority = 0,
        public int $schemaVersion = 1,
        public bool $allowInSlots = true,
    ) {
    }
}
