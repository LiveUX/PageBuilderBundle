<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Exception;

final class BlockNotFoundException extends PageBuilderException
{
    public function __construct(public readonly string $blockType)
    {
        parent::__construct(sprintf('PageBuilder block type "%s" is not registered.', $blockType));
    }
}
