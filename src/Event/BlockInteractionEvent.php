<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Event;

use Symfony\Contracts\EventDispatcher\Event;

/**
 * Dispatched when the optional click-tracking beacon receives a storefront block interaction
 * (including A/B experiment & variant attribution when the block sits inside `core.ab_test`).
 */
final class BlockInteractionEvent extends Event
{
    public function __construct(
        public readonly string $pageKey,
        public readonly string $blockId,
        public readonly string $blockType,
        public readonly string $action = 'click',
        public readonly string $experiment = '',
        public readonly string $variant = '',
        public readonly string $href = '',
        public readonly string $label = '',
    ) {
    }
}
