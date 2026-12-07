<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Contract;

interface MediaPickerInterface
{
    public function isAvailable(): bool;

    public function getProviderName(): string;

    /**
     * @return array<string, mixed>
     */
    public function getPickerConfig(): array;
}
