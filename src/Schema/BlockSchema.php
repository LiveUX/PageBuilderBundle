<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Schema;

final class BlockSchema
{
    /** @var list<FieldDefinition> */
    private array $fields = [];

    public static function create(): self
    {
        return new self();
    }

    /**
     * @param array<string, mixed>  $options
     * @param list<FieldDefinition> $children
     */
    public function addField(
        string $name,
        FieldType $type,
        string $label,
        mixed $default = null,
        bool $required = false,
        string $tab = 'content',
        string $help = '',
        array $options = [],
        array $children = [],
    ): self {
        $this->fields[] = new FieldDefinition($name, $type, $label, $default, $required, $tab, $help, $options, $children);

        return $this;
    }

    public function addText(string $name, string $label, string $default = '', bool $required = false, string $help = ''): self
    {
        return $this->addField($name, FieldType::TEXT, $label, $default, $required, 'content', $help);
    }

    public function addTextarea(string $name, string $label, string $default = '', string $help = ''): self
    {
        return $this->addField($name, FieldType::TEXTAREA, $label, $default, false, 'content', $help);
    }

    public function addRichText(string $name, string $label, string $default = '', string $help = ''): self
    {
        return $this->addField($name, FieldType::RICH_TEXT, $label, $default, false, 'content', $help);
    }

    /**
     * @param array<string, mixed> $options
     */
    public function addMedia(string $name, string $label, string $default = '', array $options = []): self
    {
        return $this->addField($name, FieldType::MEDIA, $label, $default, false, 'content', '', $options);
    }

    public function addLink(string $name, string $label, string $default = ''): self
    {
        return $this->addField($name, FieldType::LINK, $label, $default);
    }

    /**
     * @param array<string, string> $choices
     */
    public function addSelect(string $name, string $label, array $choices, string $default = '', string $tab = 'content'): self
    {
        return $this->addField($name, FieldType::SELECT, $label, $default, false, $tab, '', ['choices' => $choices]);
    }

    public function addToggle(string $name, string $label, bool $default = false, string $tab = 'content'): self
    {
        return $this->addField($name, FieldType::TOGGLE, $label, $default, false, $tab);
    }

    public function addNumber(string $name, string $label, int $default = 0, ?int $min = null, ?int $max = null): self
    {
        return $this->addField($name, FieldType::NUMBER, $label, $default, false, 'content', '', ['min' => $min, 'max' => $max]);
    }

    /**
     * Date & time field rendered as a native datetime-local input (value format: Y-m-d\TH:i).
     */
    public function addDateTime(string $name, string $label, string $default = '', bool $required = false, string $help = ''): self
    {
        return $this->addField($name, FieldType::DATETIME, $label, $default, $required, 'content', $help);
    }

    /**
     * Design-token color picker (e.g. primary, muted, accent) so blocks stay theme-safe.
     *
     * @param array<string, string> $choices label => token
     */
    public function addColorToken(string $name, string $label, array $choices, string $default = '', string $tab = 'style'): self
    {
        return $this->addField($name, FieldType::SELECT, $label, $default, false, $tab, '', ['choices' => $choices]);
    }

    /**
     * @param list<FieldDefinition> $children
     */
    public function addRepeater(string $name, string $label, array $children, array $default = []): self
    {
        return $this->addField($name, FieldType::REPEATER, $label, $default, false, 'content', '', [], $children);
    }

    public function addEntityPicker(string $name, string $label, string $refType, bool $multiple = false): self
    {
        return $this->addField(
            $name,
            FieldType::ENTITY_PICKER,
            $label,
            $multiple ? [] : null,
            false,
            'content',
            '',
            ['refType' => $refType, 'multiple' => $multiple],
        );
    }

    public function addCode(string $name, string $label, string $default = '', string $language = 'html'): self
    {
        return $this->addField($name, FieldType::CODE, $label, $default, false, 'content', '', ['language' => $language]);
    }

    /**
     * @return list<FieldDefinition>
     */
    public function getFields(): array
    {
        return $this->fields;
    }

    /**
     * @return array<string, mixed>
     */
    public function getDefaults(): array
    {
        $defaults = [];
        foreach ($this->fields as $field) {
            $defaults[$field->name] = $field->default;
        }

        return $defaults;
    }

    /**
     * Coerces raw block data values against declared field definitions so malformed JSON
     * or tampered payloads cannot cause type confusion (e.g. Array-to-string conversion).
     *
     * @param array<string, mixed> $raw
     *
     * @return array<string, mixed>
     */
    public function sanitizeData(array $raw): array
    {
        $clean = [];
        foreach ($this->fields as $field) {
            $val = array_key_exists($field->name, $raw) ? $raw[$field->name] : $field->default;
            $clean[$field->name] = $this->sanitizeFieldValue($field, $val);
        }

        return $clean;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function toArray(): array
    {
        return array_map(static fn (FieldDefinition $f): array => $f->toArray(), $this->fields);
    }

    private function sanitizeFieldValue(FieldDefinition $field, mixed $value, int $depth = 0): mixed
    {
        if ($field->type === FieldType::NUMBER) {
            if (is_int($value)) {
                $num = $value;
            } elseif (is_numeric($value) && is_finite((float) $value)) {
                $f = (float) $value;
                $num = $f >= (float) PHP_INT_MAX ? PHP_INT_MAX : ($f <= (float) PHP_INT_MIN ? PHP_INT_MIN : (int) $f);
            } else {
                $num = is_int($field->default) ? $field->default : 0;
            }
            $min = $field->options['min'] ?? null;
            $max = $field->options['max'] ?? null;
            if (is_int($min) && $num < $min) {
                $num = $min;
            }
            if (is_int($max) && $num > $max) {
                $num = $max;
            }

            return $num;
        }

        if ($field->type === FieldType::TOGGLE) {
            if (is_bool($value)) {
                return $value;
            }
            if (in_array($value, [1, '1', 'true'], true)) {
                return true;
            }
            if (in_array($value, [0, '0', 'false'], true)) {
                return false;
            }

            return is_bool($field->default) ? $field->default : false;
        }

        if ($field->type === FieldType::ENTITY_PICKER) {
            $isMultiple = (bool) ($field->options['multiple'] ?? false);
            if ($value === null || $value === '' || $value === []) {
                return $isMultiple ? [] : null;
            }
            if (!is_array($value) && !is_scalar($value)) {
                if ($isMultiple) {
                    return is_array($field->default) ? self::sanitizeEntityPickerIds($field->default) : [];
                }

                return is_scalar($field->default) ? (self::sanitizeEntityPickerIds($field->default)[0] ?? null) : null;
            }

            $ids = self::sanitizeEntityPickerIds($value);

            return $isMultiple ? $ids : ($ids[0] ?? null);
        }

        if ($field->type === FieldType::SELECT || $field->type === FieldType::COLOR_TOKEN) {
            $strVal = is_string($value) ? $value : ((is_int($value) || (is_float($value) && is_finite($value))) ? (string) $value : null);
            $choices = is_array($field->options['choices'] ?? null) ? array_values($field->options['choices']) : [];
            if ($strVal !== null) {
                if ($choices === []) {
                    return $strVal;
                }
                foreach ($choices as $choice) {
                    if (is_scalar($choice) && (string) $choice === $strVal) {
                        return is_int($choice) && is_numeric($strVal) ? $choice : $strVal;
                    }
                }
                if (($field->options['allowUnlisted'] ?? false) === true) {
                    $trimmed = trim($strVal);
                    if ($trimmed === '' || preg_match('/^[A-Za-z0-9_.:-]{1,64}$/', $trimmed) === 1) {
                        return $trimmed;
                    }
                }
            }

            if (is_int($field->default)) {
                return $field->default;
            }

            return is_scalar($field->default)
                ? (string) $field->default
                : (is_int($choices[0] ?? null) ? $choices[0] : (is_scalar($choices[0] ?? null) ? (string) $choices[0] : ''));
        }

        if ($field->type === FieldType::REPEATER) {
            if ($depth >= 4) {
                return [];
            }
            if (!is_array($value)) {
                return is_array($field->default) ? $this->sanitizeRepeaterItems($field, $field->default, $depth) : [];
            }

            return $this->sanitizeRepeaterItems($field, $value, $depth);
        }

        if (is_string($value)) {
            return $value;
        }
        if (is_int($value) || (is_float($value) && is_finite($value))) {
            return (string) $value;
        }

        return is_string($field->default) ? $field->default : '';
    }

    /**
     * @param array<mixed> $items
     *
     * @return list<array<string, mixed>>
     */
    private function sanitizeRepeaterItems(FieldDefinition $repeater, array $items, int $depth = 0): array
    {
        $out = [];
        foreach (array_slice($items, 0, 50) as $item) {
            if (!is_array($item)) {
                continue;
            }
            $row = [];
            foreach ($repeater->children as $child) {
                $childVal = array_key_exists($child->name, $item) ? $item[$child->name] : $child->default;
                $row[$child->name] = $this->sanitizeFieldValue($child, $childVal, $depth + 1);
            }
            $out[] = $row;
        }

        return $out;
    }

    /**
     * @return list<string>
     */
    private static function sanitizeEntityPickerIds(mixed $raw): array
    {
        $items = [];
        if (is_array($raw)) {
            $items = $raw;
        } elseif (is_string($raw)) {
            $items = explode(',', $raw);
        } elseif (is_int($raw) || (is_float($raw) && is_finite($raw))) {
            $items = [(string) $raw];
        }

        $clean = [];
        $seen = [];
        foreach ($items as $item) {
            if (!is_string($item) && !is_int($item) && !(is_float($item) && is_finite($item))) {
                continue;
            }
            $id = trim((string) $item);
            if ($id === '' || isset($seen[$id]) || preg_match('/^[A-Za-z0-9_.:-]{1,64}$/', $id) !== 1) {
                continue;
            }
            $seen[$id] = true;
            $clean[] = $id;
            if (count($clean) >= 50) {
                break;
            }
        }

        return $clean;
    }
}
