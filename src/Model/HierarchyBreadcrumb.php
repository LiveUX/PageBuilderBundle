<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Model;

final readonly class HierarchyBreadcrumb
{
    public function __construct(
        public ?string $id,
        public string $title,
    ) {
    }
}
