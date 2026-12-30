<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Registry;

use LiveUX\PageBuilderBundle\Contract\EntityPickerProviderInterface;

/**
 * Collects application-provided EntityPickerProviderInterface services, indexed by refType,
 * and normalizes/sanitizes their output so editor templates never receive untrusted shapes.
 */
final class EntityPickerRegistry
{
    public const int MAX_QUERY_LENGTH = 100;
    public const int MAX_SELECTED = 50;

    /** @var ?array<string, EntityPickerProviderInterface> */
    private ?array $indexed = null;

    /**
     * @param iterable<EntityPickerProviderInterface> $providers
     */
    public function __construct(
        private readonly iterable $providers = [],
    ) {
    }

    public function has(string $refType): bool
    {
        return $refType !== '' && isset($this->index()[$refType]);
    }

    /**
     * @return list<array{id: string, label: string, hint: string}>
     */
    public function search(string $refType, string $query, int $limit = 8): array
    {
        $provider = $this->index()[$refType] ?? null;
        $term = mb_substr(trim($query), 0, self::MAX_QUERY_LENGTH);
        if ($provider === null || $term === '') {
            return [];
        }

        $results = [];
        foreach ($provider->search($term, max(1, min(25, $limit))) as $row) {
            $normalized = $this->normalizeRow($row);
            if ($normalized !== null && !isset($results[$normalized['id']])) {
                $results[$normalized['id']] = $normalized;
            }
        }

        return array_values($results);
    }

    /**
     * @param list<string> $ids
     *
     * @return array<string, string> id => label
     */
    public function getLabels(string $refType, array $ids): array
    {
        $provider = $this->index()[$refType] ?? null;
        $cleanIds = self::sanitizeIds($ids);
        if ($provider === null || $cleanIds === []) {
            return [];
        }

        $labels = [];
        foreach ($provider->getLabels($cleanIds) as $id => $label) {
            $labels[(string) $id] = trim((string) $label);
        }

        return $labels;
    }

    /**
     * Parses a stored picker value (CSV string, scalar, or list) into a safe unique ID list.
     *
     * @return list<string>
     */
    public static function sanitizeIds(mixed $raw): array
    {
        if (is_string($raw)) {
            $raw = explode(',', $raw);
        } elseif (is_int($raw) || (is_float($raw) && is_finite($raw))) {
            $raw = [(string) $raw];
        }
        if (!is_array($raw)) {
            return [];
        }

        $ids = [];
        foreach ($raw as $value) {
            if (!is_string($value) && !is_int($value) && !(is_float($value) && is_finite($value))) {
                continue;
            }
            $id = trim((string) $value);
            if ($id !== '' && preg_match('/^[A-Za-z0-9_.:-]{1,64}$/', $id) === 1) {
                $ids[$id] = $id;
            }
            if (count($ids) >= self::MAX_SELECTED) {
                break;
            }
        }

        return array_values($ids);
    }

    /**
     * @return array<string, EntityPickerProviderInterface>
     */
    private function index(): array
    {
        if ($this->indexed !== null) {
            return $this->indexed;
        }

        $this->indexed = [];
        foreach ($this->providers as $provider) {
            $this->indexed[$provider->getRefType()] = $provider;
        }

        return $this->indexed;
    }

    /**
     * @return array{id: string, label: string, hint: string}|null
     */
    private function normalizeRow(mixed $row): ?array
    {
        if (!is_array($row) || !array_key_exists('id', $row)) {
            return null;
        }
        $ids = self::sanitizeIds([$row['id']]);
        if ($ids === []) {
            return null;
        }

        $rawLabel = $row['label'] ?? null;
        $rawHint = $row['hint'] ?? null;

        return [
            'id' => $ids[0],
            'label' => trim((is_string($rawLabel) || is_int($rawLabel) || (is_float($rawLabel) && is_finite($rawLabel))) ? (string) $rawLabel : $ids[0]),
            'hint' => trim((is_string($rawHint) || is_int($rawHint) || (is_float($rawHint) && is_finite($rawHint))) ? (string) $rawHint : ''),
        ];
    }
}
