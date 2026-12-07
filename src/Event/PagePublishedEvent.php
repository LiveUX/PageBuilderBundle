<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Event;

use LiveUX\PageBuilderBundle\Model\PageDocument;
use Symfony\Contracts\EventDispatcher\Event;

final class PagePublishedEvent extends Event
{
    public function __construct(
        public readonly PageDocument $document,
    ) {
    }
}
