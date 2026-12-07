<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Block;

final readonly class BlockMetadata
{
    public function __construct(
        public string $type,
        public string $label,
        public string $group,
        public string $description,
        public string $icon,
        public int $priority,
        public int $schemaVersion,
        public bool $allowInSlots,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'type' => $this->type,
            'label' => $this->label,
            'group' => $this->group,
            'description' => $this->description,
            'icon' => $this->icon,
            'priority' => $this->priority,
            'schemaVersion' => $this->schemaVersion,
            'allowInSlots' => $this->allowInSlots,
        ];
    }
}
