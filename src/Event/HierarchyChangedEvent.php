<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Event;

use Symfony\Contracts\EventDispatcher\Event;

final class HierarchyChangedEvent extends Event
{
    /**
     * @param list<string> $affectedIds
     */
    public function __construct(
        public readonly string $providerAlias,
        public readonly string $action,
        public readonly ?string $parentId = null,
        public readonly array $affectedIds = [],
    ) {
    }
}
