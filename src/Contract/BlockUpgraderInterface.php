<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Contract;

interface BlockUpgraderInterface extends BlockInterface
{
    /**
     * Upgrades legacy block JSON data to the current schema version.
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public function upgrade(array $data, int $fromVersion): array;
}
