<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Diff;

use LiveUX\PageBuilderBundle\Model\BlockInstance;

/**
 * Block-level comparison between two page versions (including nested slot children).
 * Blocks are matched by ID; reports added / removed / changed (with field names) / moved.
 */
final class BlockTreeDiffer
{
    public const string ADDED = 'added';
    public const string REMOVED = 'removed';
    public const string CHANGED = 'changed';
    public const string MOVED = 'moved';

    /**
     * @param list<BlockInstance> $old
     * @param list<BlockInstance> $new
     *
     * @return list<array{status: string, id: string, type: string, fields: list<string>}>
     */
    public function diff(array $old, array $new): array
    {
        $before = $this->flatten($old);
        $after = $this->flatten($new);
        $entries = [];

        foreach ($after as $id => $item) {
            $blockId = $item['block']->id;
            if (!isset($before[$id])) {
                $entries[] = ['status' => self::ADDED, 'id' => $blockId, 'type' => $item['block']->type, 'fields' => []];
                continue;
            }

            $changedFields = $this->changedFields($before[$id]['block'], $item['block']);
            if ($changedFields !== []) {
                $entries[] = ['status' => self::CHANGED, 'id' => $blockId, 'type' => $item['block']->type, 'fields' => $changedFields];
            } elseif ($before[$id]['path'] !== $item['path']) {
                $entries[] = ['status' => self::MOVED, 'id' => $blockId, 'type' => $item['block']->type, 'fields' => []];
            }
        }

        foreach ($before as $id => $item) {
            if (!isset($after[$id])) {
                $entries[] = ['status' => self::REMOVED, 'id' => $item['block']->id, 'type' => $item['block']->type, 'fields' => []];
            }
        }

        return $entries;
    }

    /**
     * @return list<string>
     */
    private function changedFields(BlockInstance $a, BlockInstance $b): array
    {
        $fields = [];
        foreach (array_unique([...array_keys($a->data), ...array_keys($b->data)]) as $name) {
            if (!$this->same($a->data[$name] ?? null, $b->data[$name] ?? null)) {
                $fields[] = (string) $name;
            }
        }

        $meta = [
            'type' => [$a->type, $b->type],
            'schemaVersion' => [$a->schemaVersion, $b->schemaVersion],
            'active' => [$a->active, $b->active],
            'visibility' => [$a->visibility, $b->visibility],
            'schedule' => [$a->schedule, $b->schedule],
            'style' => [$a->style, $b->style],
            'locked' => [$a->locked, $b->locked],
            'globalRef' => [$a->globalRef, $b->globalRef],
            'note' => [$a->note, $b->note],
        ];
        foreach ($meta as $name => [$x, $y]) {
            if (!$this->same($x, $y)) {
                $fields[] = '@' . $name;
            }
        }

        return $fields;
    }

    /**
     * Strict comparison that ignores associative key order (stored JSON may be re-ordered).
     */
    private function same(mixed $a, mixed $b): bool
    {
        return $this->canonical($a) === $this->canonical($b);
    }

    private function canonical(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (!array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map(fn (mixed $v): mixed => $this->canonical($v), $value);
    }

    /**
     * @param list<BlockInstance> $blocks
     *
     * @return array<string, array{block: BlockInstance, path: string}>
     */
    private function flatten(array $blocks, string $prefix = '', int $depth = 0): array
    {
        $out = [];
        foreach (array_values($blocks) as $index => $block) {
            $path = $prefix . $index;
            $out[$block->id] = ['block' => $block, 'path' => $path];
            if ($depth < 6) {
                foreach ($block->slots as $slotName => $children) {
                    $out += $this->flatten($children, $block->id . '/' . $slotName . ':', $depth + 1);
                }
            }
        }

        return $out;
    }
}
