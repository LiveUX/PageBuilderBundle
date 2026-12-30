<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Model;

final readonly class BlockInstance
{
    /**
     * @param array<string, mixed>               $data
     * @param array<string, list<BlockInstance>> $slots
     * @param array<string, mixed>               $style
     * @param array<string, mixed>               $visibility
     * @param array<string, ?string>             $schedule
     */
    public function __construct(
        public string $id,
        public string $type,
        public int $schemaVersion = 1,
        public bool $active = true,
        public array $data = [],
        public array $slots = [],
        public array $style = [],
        public array $visibility = [],
        public array $schedule = [],
        public bool $locked = false,
        public ?string $globalRef = null,
        public string $note = '',
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $serializedSlots = [];
        foreach ($this->slots as $slotName => $children) {
            $serializedSlots[$slotName] = array_map(
                static fn (self $child): array => $child->toArray(),
                $children,
            );
        }

        return [
            'id' => $this->id,
            'type' => $this->type,
            'v' => $this->schemaVersion,
            'active' => $this->active,
            'data' => $this->data,
            'slots' => $serializedSlots,
            'style' => $this->style,
            'visibility' => $this->visibility,
            'schedule' => $this->schedule,
            'locked' => $this->locked,
            'globalRef' => $this->globalRef,
            'note' => $this->note,
        ];
    }

    /**
     * @param array<string, mixed> $raw
     */
    public static function fromArray(array $raw, int $depth = 0): self
    {
        $slots = [];
        if ($depth < 6 && is_array($raw['slots'] ?? null)) {
            foreach (array_slice($raw['slots'], 0, 32, true) as $slotName => $children) {
                if (!is_string($slotName) || !is_array($children)) {
                    continue;
                }
                $parsedChildren = [];
                foreach (array_slice($children, 0, 200) as $childRaw) {
                    if (is_array($childRaw)) {
                        $parsedChildren[] = self::fromArray($childRaw, $depth + 1);
                    }
                }
                $slots[$slotName] = $parsedChildren;
            }
        }

        $schedule = [];
        if (is_array($raw['schedule'] ?? null)) {
            $startAt = $raw['schedule']['startAt'] ?? null;
            $endAt = $raw['schedule']['endAt'] ?? null;
            $schedule['startAt'] = is_string($startAt) && trim($startAt) !== '' ? trim($startAt) : null;
            $schedule['endAt'] = is_string($endAt) && trim($endAt) !== '' ? trim($endAt) : null;
        }

        $rawId = is_string($raw['id'] ?? null) ? trim($raw['id']) : '';
        $rawGlobalRef = is_string($raw['globalRef'] ?? null)
            ? mb_substr(trim((string) preg_replace('/[\x00-\x1F\x7F]+/', '', $raw['globalRef'])), 0, 120)
            : '';

        return new self(
            id: $rawId !== '' ? mb_substr($rawId, 0, 64) : 'blk_' . bin2hex(random_bytes(5)),
            type: is_string($raw['type'] ?? null) ? mb_substr($raw['type'], 0, 120) : 'core.unknown',
            schemaVersion: is_int($raw['v'] ?? null) ? $raw['v'] : (is_int($raw['schemaVersion'] ?? null) ? $raw['schemaVersion'] : 1),
            active: self::toBool($raw['active'] ?? true, true),
            data: is_array($raw['data'] ?? null) ? self::normalizeData($raw['data']) : [],
            slots: $slots,
            style: self::normalizeStyle($raw['style'] ?? null),
            visibility: self::normalizeVisibility($raw['visibility'] ?? null),
            schedule: $schedule,
            locked: self::toBool($raw['locked'] ?? false, false),
            globalRef: $rawGlobalRef !== '' ? $rawGlobalRef : null,
            note: is_string($raw['note'] ?? null) ? $raw['note'] : '',
        );
    }

    /**
     * Strips non-finite floats (INF/-INF/NAN from JSON 1e309) and non-JSON types so encoding never crashes.
     *
     * @param array<mixed> $data
     *
     * @return array<mixed>
     */
    private static function normalizeData(array $data, int $depth = 0): array
    {
        if ($depth >= 32) {
            return [];
        }

        $clean = [];
        foreach ($data as $k => $v) {
            if (is_array($v)) {
                $clean[$k] = self::normalizeData($v, $depth + 1);
            } elseif (is_float($v)) {
                $clean[$k] = is_finite($v) ? $v : null;
            } elseif (is_string($v) || is_int($v) || is_bool($v) || $v === null) {
                $clean[$k] = $v;
            } else {
                $clean[$k] = null;
            }
        }

        return $clean;
    }

    private static function toBool(mixed $value, bool $default): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (in_array($value, [1, '1', 'true'], true)) {
            return true;
        }
        if (in_array($value, [0, '0', 'false'], true)) {
            return false;
        }

        return $default;
    }

    /**
     * Sanitizes a single block style value against CSS-breaking tokens (semicolons, braces, url(), expression()).
     */
    public static function sanitizeStyleValue(mixed $value): ?string
    {
        if (!is_string($value) && !is_int($value) && !(is_float($value) && is_finite($value))) {
            return null;
        }

        $trimmed = trim((string) $value);
        if ($trimmed === '') {
            return '';
        }

        if (
            preg_match('/[\x00-\x1F\x7F;{}<>\\\\"\']/', $trimmed) === 1
            || str_contains($trimmed, '/*')
            || str_contains($trimmed, '*/')
            || preg_match('/(?:\b(?:url|expression|behavior|image-set)|(?<![a-z0-9_-])-moz-binding)\s*\(/i', $trimmed) === 1
            || preg_match('/@import\b/i', $trimmed) === 1
        ) {
            return null;
        }

        return mb_substr($trimmed, 0, 120);
    }

    /**
     * @return array<string, mixed>
     */
    private static function normalizeStyle(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }

        $clean = [];
        foreach ($raw as $key => $value) {
            if (count($clean) >= 32) {
                break;
            }
            if (!is_string($key) || preg_match('/^[a-zA-Z0-9_-]{1,40}$/', $key) !== 1) {
                continue;
            }
            $safeVal = self::sanitizeStyleValue($value);
            if ($safeVal === null) {
                continue;
            }
            $clean[$key] = $safeVal;
        }

        return $clean;
    }

    /**
     * @return array<string, mixed>
     */
    private static function normalizeVisibility(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }

        $clean = [];
        foreach (['desktop', 'mobile'] as $flag) {
            if (array_key_exists($flag, $raw) && $raw[$flag] !== null) {
                $clean[$flag] = self::toBool($raw[$flag], true);
            }
        }
        foreach (['role', 'utm'] as $field) {
            if (is_string($raw[$field] ?? null)) {
                $clean[$field] = mb_substr(trim($raw[$field]), 0, 120);
            }
        }

        return $clean;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function withData(array $data): self
    {
        return new self(
            id: $this->id,
            type: $this->type,
            schemaVersion: $this->schemaVersion,
            active: $this->active,
            data: $data,
            slots: $this->slots,
            style: $this->style,
            visibility: $this->visibility,
            schedule: $this->schedule,
            locked: $this->locked,
            globalRef: $this->globalRef,
            note: $this->note,
        );
    }

    /**
     * @param array<string, mixed> $data
     */
    public function withUpgradedData(array $data, int $schemaVersion): self
    {
        return new self(
            id: $this->id,
            type: $this->type,
            schemaVersion: $schemaVersion,
            active: $this->active,
            data: $data,
            slots: $this->slots,
            style: $this->style,
            visibility: $this->visibility,
            schedule: $this->schedule,
            locked: $this->locked,
            globalRef: $this->globalRef,
            note: $this->note,
        );
    }

    public function withActive(bool $active): self
    {
        return new self(
            id: $this->id,
            type: $this->type,
            schemaVersion: $this->schemaVersion,
            active: $active,
            data: $this->data,
            slots: $this->slots,
            style: $this->style,
            visibility: $this->visibility,
            schedule: $this->schedule,
            locked: $this->locked,
            globalRef: $this->globalRef,
            note: $this->note,
        );
    }
}
