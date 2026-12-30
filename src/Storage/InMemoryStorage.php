<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Storage;

use DateTimeImmutable;
use LiveUX\PageBuilderBundle\Contract\PageStorageInterface;
use LiveUX\PageBuilderBundle\Exception\PageBuilderException;
use LiveUX\PageBuilderBundle\Exception\PageConflictException;
use LiveUX\PageBuilderBundle\Model\PageDocument;
use LiveUX\PageBuilderBundle\Model\PageKey;
use LiveUX\PageBuilderBundle\Model\PageSchedule;
use LiveUX\PageBuilderBundle\Model\ReferenceUsage;
use LiveUX\PageBuilderBundle\Model\Revision;

final class InMemoryStorage implements PageStorageInterface
{
    /** @var array<string, PageDocument> */
    private array $documents = [];

    /** @var array<string, list<Revision>> */
    private array $revisions = [];

    /** @var array<string, list<ReferenceUsage>> */
    private array $references = [];

    public function __construct(
        private readonly ?ReferenceExtractor $referenceExtractor = null,
    ) {
    }

    public function load(PageKey $key): ?PageDocument
    {
        return $this->documents[$key->toString()] ?? null;
    }

    public function saveDraft(PageKey $key, array $draftBlocks, ?int $expectedVersion = null, ?string $updatedBy = null, ?array $draftMeta = null): PageDocument
    {
        $base = $this->baseFor($key, $expectedVersion);
        $doc = $base->withDraft($draftBlocks, $draftMeta, $base->version + 1, new DateTimeImmutable(), $updatedBy);

        return $this->store($doc);
    }

    public function publish(
        PageKey $key,
        ?string $publishedBy = null,
        string $note = '',
        ?array $draftBlocks = null,
        ?int $expectedVersion = null,
        ?array $meta = null,
        bool $keepDraft = false,
    ): PageDocument {
        $base = $this->baseFor($key, $expectedVersion);
        $now = new DateTimeImmutable();
        $blocks = $draftBlocks ?? $base->draftBlocks;
        $doc = $base->withPublished($blocks, $meta ?? $base->draftMeta, $base->version + 1, $now, $publishedBy, $keepDraft);

        $id = $key->toString();
        $this->revisions[$id] ??= [];
        array_unshift($this->revisions[$id], new Revision(
            id: 'rev_' . bin2hex(random_bytes(6)),
            pageKey: $key,
            version: $doc->version,
            blocks: $blocks,
            createdAt: $now,
            createdBy: $publishedBy,
            note: mb_substr($note, 0, 255),
        ));
        $this->revisions[$id] = array_slice($this->revisions[$id], 0, 50);

        return $this->store($doc);
    }

    public function saveSchedule(
        PageKey $key,
        ?PageSchedule $schedule,
        ?int $expectedVersion = null,
        ?string $updatedBy = null,
        ?array $draftBlocks = null,
        ?array $draftMeta = null,
    ): PageDocument {
        $base = $this->baseFor($key, $expectedVersion);
        $now = new DateTimeImmutable();
        $nextVersion = $base->version + 1;
        $effectiveBase = $draftBlocks !== null
            ? $base->withDraft($draftBlocks, $draftMeta, $nextVersion, $now, $updatedBy)
            : $base;
        $resolvedSchedule = ($draftMeta === null && $schedule !== null && $schedule->meta === [])
            ? new PageSchedule($schedule->publishAt, $schedule->blocks, $effectiveBase->draftMeta, $schedule->scheduledBy)
            : $schedule;

        return $this->store($effectiveBase->withSchedule($resolvedSchedule, $nextVersion, $now, $updatedBy));
    }

    public function delete(PageKey $key): void
    {
        $id = $key->toString();
        unset($this->documents[$id], $this->revisions[$id], $this->references[$id]);
    }

    public function listRevisions(PageKey $key, int $limit = 20): array
    {
        return array_slice($this->revisions[$key->toString()] ?? [], 0, max(1, $limit));
    }

    public function restoreRevision(PageKey $key, string $revisionId, ?string $restoredBy = null, ?int $expectedVersion = null): PageDocument
    {
        foreach ($this->revisions[$key->toString()] ?? [] as $rev) {
            if ($rev->id === $revisionId) {
                return $this->saveDraft($key, $rev->blocks, $expectedVersion, $restoredBy);
            }
        }

        throw new PageBuilderException(sprintf('Revision "%s" not found for page "%s".', $revisionId, $key->toString()));
    }

    public function listPages(): array
    {
        $keys = array_values(array_map(static fn (PageDocument $d): PageKey => $d->key, $this->documents));
        usort($keys, static fn (PageKey $a, PageKey $b): int => strcmp($a->toString(), $b->toString()));

        return $keys;
    }

    /**
     * @param list<string> $refIds
     *
     * @return list<ReferenceUsage>
     */
    public function findUsagesMany(string $refType, array $refIds, bool $prefixMatch = false): array
    {
        $targets = [];
        foreach ($refIds as $rawId) {
            if ($rawId === '') {
                continue;
            }
            if ($prefixMatch) {
                $base = rtrim($rawId, '/');
                if ($base !== '') {
                    $targets[$base] = $base . '/';
                }
            } else {
                $targets[$rawId] = true;
            }
        }
        if ($targets === []) {
            return [];
        }

        $matches = [];
        foreach ($this->references as $usages) {
            foreach ($usages as $usage) {
                if ($usage->refType !== $refType) {
                    continue;
                }
                if ($prefixMatch) {
                    foreach ($targets as $base => $prefix) {
                        if ($usage->refId === (string) $base || str_starts_with($usage->refId, (string) $prefix)) {
                            $matches[] = $usage;
                            break;
                        }
                    }
                } elseif (isset($targets[$usage->refId])) {
                    $matches[] = $usage;
                }
            }
        }

        return $matches;
    }

    public function findUsages(string $refType, string $refId, bool $prefixMatch = false): array
    {
        return $this->findUsagesMany($refType, $refId !== '' ? [$refId] : [], $prefixMatch);
    }

    private function baseFor(PageKey $key, ?int $expectedVersion): PageDocument
    {
        $existing = $this->documents[$key->toString()] ?? null;
        $actualVersion = $existing?->version ?? 0;
        if ($expectedVersion !== null && $actualVersion !== $expectedVersion) {
            throw new PageConflictException($key->toString(), $expectedVersion, $actualVersion);
        }

        return $existing ?? PageDocument::blank($key);
    }

    private function store(PageDocument $doc): PageDocument
    {
        $this->documents[$doc->key->toString()] = $doc;
        $this->reindex($doc);

        return $doc;
    }

    private function reindex(PageDocument $doc): void
    {
        if ($this->referenceExtractor === null) {
            return;
        }

        $this->references[$doc->key->toString()] = $this->referenceExtractor->extractDocument($doc);
    }
}
