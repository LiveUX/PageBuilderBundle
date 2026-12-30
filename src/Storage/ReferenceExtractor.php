<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Storage;

use LiveUX\PageBuilderBundle\Contract\BlockUpgraderInterface;
use LiveUX\PageBuilderBundle\Contract\SlotContainerInterface;
use LiveUX\PageBuilderBundle\Model\BlockInstance;
use LiveUX\PageBuilderBundle\Model\PageDocument;
use LiveUX\PageBuilderBundle\Model\ReferenceUsage;
use LiveUX\PageBuilderBundle\Registry\BlockRegistry;
use LiveUX\PageBuilderBundle\Schema\FieldDefinition;
use LiveUX\PageBuilderBundle\Schema\FieldType;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Extracts entity and media references from BlockInstance trees for usage guards and deletion warnings.
 */
final class ReferenceExtractor implements ResetInterface
{
    /** @var array<string, list<FieldDefinition>> */
    private array $schemaFieldsCache = [];

    public function __construct(
        private readonly BlockRegistry $blockRegistry,
    ) {
    }

    public function reset(): void
    {
        $this->schemaFieldsCache = [];
    }

    /**
     * References from every stored snapshot of a page (draft, published, and pending schedule),
     * so media used by a scheduled version is protected from deletion too.
     *
     * @return list<ReferenceUsage>
     */
    public function extractDocument(PageDocument $doc): array
    {
        $id = $doc->key->toString();
        $usages = $this->extract($id, 'draft', $doc->draftBlocks);
        $this->appendMetaImageUsage($usages, $id, 'draft', $doc->draftMeta);

        if ($doc->publishedBlocks !== null) {
            array_push($usages, ...$this->extract($id, 'published', $doc->publishedBlocks));
            $this->appendMetaImageUsage($usages, $id, 'published', $doc->publishedMeta);
        }
        if ($doc->schedule !== null) {
            array_push($usages, ...$this->extract($id, 'scheduled', $doc->schedule->blocks));
            $this->appendMetaImageUsage($usages, $id, 'scheduled', $doc->schedule->meta);
        }

        return $usages;
    }

    /**
     * @param list<ReferenceUsage> $usages
     * @param array<string, mixed> $meta
     */
    private function appendMetaImageUsage(array &$usages, string $pageKey, string $status, array $meta): void
    {
        $ogImage = $meta['ogImage'] ?? null;
        if (!is_string($ogImage)) {
            return;
        }
        $normalized = $this->normalizeMediaRefId($ogImage);
        if ($normalized !== '') {
            $usages[] = new ReferenceUsage($pageKey, $status, '_page_meta', 'page.meta', 'media', $normalized);
        }
    }

    /**
     * @param list<BlockInstance> $blocks
     *
     * @return list<ReferenceUsage>
     */
    public function extract(string $pageKey, string $status, array $blocks): array
    {
        $usages = [];
        /** @var array<string, true> $seen */
        $seen = [];
        foreach ($blocks as $block) {
            $this->extractFromBlock($pageKey, $status, $block, $usages, $seen);
        }

        return $usages;
    }

    /**
     * @param list<ReferenceUsage> $usages
     * @param array<string, true>  $seen
     */
    private function extractFromBlock(string $pageKey, string $status, BlockInstance $block, array &$usages, array &$seen, int $depth = 0): void
    {
        if ($depth > 6) {
            return;
        }
        $definedSlots = null;
        if ($this->blockRegistry->has($block->type)) {
            $handler = $this->blockRegistry->get($block->type);
            $meta = $this->blockRegistry->getMetadata($block->type);
            $data = $block->data;
            $effectiveBlock = $block;
            if ($handler instanceof BlockUpgraderInterface && $meta !== null && $block->schemaVersion < $meta->schemaVersion) {
                $data = $handler->upgrade($data, $block->schemaVersion);
                $effectiveBlock = $block->withUpgradedData($data, $meta->schemaVersion);
            }
            $fields = $this->schemaFieldsCache[$block->type]
                ??= $handler->getSchema()->getFields();
            $this->extractFromFields($pageKey, $status, $effectiveBlock, $fields, $data, $usages, $seen, 0);
            $definedSlots = $handler instanceof SlotContainerInterface
                ? array_keys($handler->getSlotDefinitions($effectiveBlock))
                : null;
        }

        foreach ($block->slots as $slotName => $children) {
            if ($definedSlots !== null && !in_array($slotName, $definedSlots, true)) {
                continue;
            }
            foreach ($children as $child) {
                $this->extractFromBlock($pageKey, $status, $child, $usages, $seen, $depth + 1);
            }
        }
    }

    /**
     * @param list<FieldDefinition> $fields
     * @param array<string, mixed>  $data
     * @param list<ReferenceUsage>  $usages
     * @param array<string, true>   $seen
     */
    private function extractFromFields(
        string $pageKey,
        string $status,
        BlockInstance $block,
        array $fields,
        array $data,
        array &$usages,
        array &$seen,
        int $depth = 0,
    ): void {
        if ($depth > 4) {
            return;
        }
        foreach ($fields as $field) {
            $value = $data[$field->name] ?? null;
            if ($value === null || $value === '' || $value === []) {
                continue;
            }

            if ($field->type === FieldType::MEDIA && is_string($value)) {
                $normalized = $this->normalizeMediaRefId($value);
                if ($normalized !== '') {
                    $this->appendUniqueUsage($usages, $seen, $pageKey, $status, $block, 'media', $normalized);
                }
                continue;
            }

            if ($field->type === FieldType::LINK && is_string($value)) {
                $normalized = $this->normalizeMediaRefId($value);
                if ($normalized !== '' && preg_match('~\.(?:mp4|webm|ogg|mp3|wav|pdf|zip|docx?|xlsx?|pptx?|csv|jpe?g|png|gif|webp|avif|svg)$~i', $normalized) === 1) {
                    $this->appendUniqueUsage($usages, $seen, $pageKey, $status, $block, 'media', $normalized);
                }
                continue;
            }

            if ($field->type === FieldType::ENTITY_PICKER) {
                $refType = is_string($field->options['refType'] ?? null) ? $field->options['refType'] : 'entity';
                $ids = is_array($value)
                    ? $value
                    : (is_string($value) ? explode(',', $value) : [$value]);
                foreach ($ids as $id) {
                    if (is_string($id) || is_int($id) || (is_float($id) && is_finite($id))) {
                        $cleanId = trim((string) $id);
                        if ($cleanId !== '') {
                            $this->appendUniqueUsage($usages, $seen, $pageKey, $status, $block, $refType, $cleanId);
                        }
                    }
                }
                continue;
            }

            if ($field->type === FieldType::REPEATER && is_array($value)) {
                foreach ($value as $item) {
                    if (is_array($item)) {
                        $this->extractFromFields($pageKey, $status, $block, $field->children, $item, $usages, $seen, $depth + 1);
                    }
                }
            }
        }
    }

    /**
     * Canonicalizes media URLs/paths by stripping query/fragment suffixes and decoding percent-encoded UTF-8 segments.
     */
    private function normalizeMediaRefId(string $value): string
    {
        $trimmed = trim($value);
        if ($trimmed === '' || preg_match('~^(?:mailto|tel|javascript|data|vbscript):~i', $trimmed) === 1) {
            return '';
        }

        $noQuery = substr($trimmed, 0, strcspn($trimmed, '?#'));
        $clean = preg_match('~^https?://~i', $noQuery) === 1 ? $noQuery : ltrim($noQuery, '/');
        if ($clean === '') {
            return '';
        }

        if (str_contains($clean, '%')) {
            $decoded = str_replace("\0", '', implode('/', array_map('rawurldecode', explode('/', $clean))));
            if (!str_contains($decoded, '..') && !str_contains($decoded, '\\') && mb_check_encoding($decoded, 'UTF-8')) {
                $clean = $decoded;
            }
        }

        return $clean;
    }

    /**
     * @param list<ReferenceUsage> $usages
     * @param array<string, true>  $seen
     */
    private function appendUniqueUsage(
        array &$usages,
        array &$seen,
        string $pageKey,
        string $status,
        BlockInstance $block,
        string $refType,
        string $refId,
    ): void {
        $dedupeKey = $status . '|' . $block->id . '|' . $refType . '|' . $refId;
        if (isset($seen[$dedupeKey])) {
            return;
        }
        $seen[$dedupeKey] = true;
        $usages[] = new ReferenceUsage($pageKey, $status, $block->id, $block->type, $refType, $refId);
    }
}
