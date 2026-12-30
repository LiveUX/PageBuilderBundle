<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Event;

use LiveUX\PageBuilderBundle\Model\PageKey;
use Symfony\Contracts\EventDispatcher\Event;

final class PageDeletedEvent extends Event
{
    public function __construct(
        public readonly PageKey $key,
    ) {
    }
}
