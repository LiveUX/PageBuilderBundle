<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Model;

final readonly class ReferenceUsage
{
    public function __construct(
        public string $pageKey,
        public string $status,
        public string $blockId,
        public string $blockType,
        public string $refType,
        public string $refId,
    ) {
    }
}
