<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Bridge\MenuBuilder;

use LiveUX\MenuBuilderBundle\Event\MenuSavedEvent;
use LiveUX\MenuBuilderBundle\Service\MenuManager;
use LiveUX\PageBuilderBundle\Event\PageDeletedEvent;
use LiveUX\PageBuilderBundle\Event\PagePublishedEvent;
use LiveUX\PageBuilderBundle\Service\PageBuilderCacheInvalidator;

/**
 * Keeps PageBuilder and MenuBuilder caches mutually synchronized whenever menus or pages change.
 */
final readonly class MenuCacheInvalidationListener
{
    public function __construct(
        private PageBuilderCacheInvalidator $cacheInvalidator,
        private ?MenuBlock $menuBlock = null,
        private ?MissingMenuAuditRule $missingMenuAuditRule = null,
        private ?MenuManager $menuManager = null,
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

    public function onPageChanged(PagePublishedEvent|PageDeletedEvent $event): void
    {
        $this->menuManager?->invalidateAllCaches();
    }
}
