<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Contract;

/**
 * Optional data source for FieldType::ENTITY_PICKER fields.
 *
 * Implement once per data type your application has (categories, products, posts, authors, ...)
 * and the Studio replaces the plain ID text input with a searchable picker for every block field
 * declared via BlockSchema::addEntityPicker($name, $label, refType: '<same refType>').
 *
 * Services implementing this interface are auto-tagged; no configuration required.
 * When no provider exists for a refType, the editor gracefully falls back to a plain ID input.
 */
interface EntityPickerProviderInterface
{
    /**
     * Must match the refType passed to BlockSchema::addEntityPicker().
     */
    public function getRefType(): string;

    /**
     * Returns at most $limit matches for the search term (an exact ID match should be included).
     *
     * @return list<array{id: string|int, label: string, hint?: string}>
     */
    public function search(string $query, int $limit = 10): array;

    /**
     * Resolves human-readable labels for already selected IDs (missing/deleted IDs are simply omitted).
     *
     * @param list<string> $ids
     *
     * @return array<string, string> id => label
     */
    public function getLabels(array $ids): array;
}
