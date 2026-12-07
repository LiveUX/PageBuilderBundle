<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Renderer;

use LiveUX\PageBuilderBundle\Contract\MediaPickerInterface;

final class BasicMediaPicker implements MediaPickerInterface
{
    public function isAvailable(): bool
    {
        return false;
    }

    public function getProviderName(): string
    {
        return 'basic_url';
    }

    public function getPickerConfig(): array
    {
        return ['mode' => 'url_input'];
    }
}
