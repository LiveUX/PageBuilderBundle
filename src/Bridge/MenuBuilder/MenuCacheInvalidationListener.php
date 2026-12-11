<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Bridge\MenuBuilder;

use LiveUX\MenuBuilderBundle\Event\MenuSavedEvent;
use LiveUX\PageBuilderBundle\Service\PageBuilderCacheInvalidator;

/**
 * Invalidates PageBuilder fragment cache tags whenever a MenuBuilder menu is saved.
 */
final readonly class MenuCacheInvalidationListener
{
    public function __construct(
        private PageBuilderCacheInvalidator $cacheInvalidator,
        private ?MenuBlock $menuBlock = null,
        private ?MissingMenuAuditRule $missingMenuAuditRule = null,
    ) {
    }

    public function __invoke(MenuSavedEvent $event): void
    {
        $this->menuBlock?->reset();
        $this->missingMenuAuditRule?->reset();
        $this->cacheInvalidator->invalidateTags([
            'menu',
            'menu_' . $event->getMenu()->code,
        ]);
    }
}
