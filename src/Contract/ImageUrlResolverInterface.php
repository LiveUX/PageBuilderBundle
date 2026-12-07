<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Contract;

interface ImageUrlResolverInterface
{
    public function resolve(?string $path, ?string $preset = null): ?string;
}
