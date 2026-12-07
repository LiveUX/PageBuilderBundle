<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Model;

use DateTimeImmutable;

final readonly class Revision
{
    /**
     * @param list<BlockInstance> $blocks
     */
    public function __construct(
        public string $id,
        public PageKey $pageKey,
        public int $version,
        public array $blocks,
        public DateTimeImmutable $createdAt,
        public ?string $createdBy = null,
        public string $note = '',
    ) {
    }
}
