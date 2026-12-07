<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Exception;

final class PageConflictException extends PageBuilderException
{
    public function __construct(
        public readonly string $pageKey,
        public readonly int $expectedVersion,
        public readonly int $actualVersion,
    ) {
        parent::__construct(sprintf(
            'Page "%s" was modified concurrently (expected version %d, found %d).',
            $pageKey,
            $expectedVersion,
            $actualVersion,
        ));
    }
}
