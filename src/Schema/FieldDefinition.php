<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Schema;

final readonly class FieldDefinition
{
    /**
     * @param array<string, mixed>  $options
     * @param list<FieldDefinition> $children
     */
    public function __construct(
        public string $name,
        public FieldType $type,
        public string $label,
        public mixed $default = null,
        public bool $required = false,
        public string $tab = 'content',
        public string $help = '',
        public array $options = [],
        public array $children = [],
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'type' => $this->type->value,
            'label' => $this->label,
            'default' => $this->default,
            'required' => $this->required,
            'tab' => $this->tab,
            'help' => $this->help,
            'options' => $this->options,
            'children' => array_map(static fn (self $c): array => $c->toArray(), $this->children),
        ];
    }
}
