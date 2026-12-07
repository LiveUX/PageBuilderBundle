<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Model;

final readonly class BlockContext
{
    /**
     * @param array<string, mixed> $preloadedData
     * @param array<string, mixed> $requestContext
     */
    public function __construct(
        public BlockInstance $block,
        public PageKey $pageKey,
        public bool $isEditor = false,
        public bool $isPreview = false,
        public int $position = 0,
        public int $depth = 0,
        public array $preloadedData = [],
        public array $requestContext = [],
    ) {
    }
}
