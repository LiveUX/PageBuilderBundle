<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Attribute;

use Attribute;

#[Attribute(Attribute::TARGET_CLASS)]
final readonly class AsPageAuditRule
{
    public function __construct(
        public int $priority = 0,
    ) {
    }
}
