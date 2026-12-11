<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Service;

use DateTimeImmutable;
use LiveUX\PageBuilderBundle\Contract\PageStorageInterface;
use LiveUX\PageBuilderBundle\Event\PageDraftSavedEvent;
use LiveUX\PageBuilderBundle\Event\PagePublishedEvent;
use LiveUX\PageBuilderBundle\Exception\PageBuilderException;
use LiveUX\PageBuilderBundle\Exception\PageConflictException;
use LiveUX\PageBuilderBundle\Model\BlockInstance;
use LiveUX\PageBuilderBundle\Model\PageDocument;
use LiveUX\PageBuilderBundle\Model\PageKey;
use LiveUX\PageBuilderBundle\Model\PageMeta;
use LiveUX\PageBuilderBundle\Model\PageSchedule;
use LiveUX\PageBuilderBundle\Model\ReferenceUsage;
use LiveUX\PageBuilderBundle\Model\Revision;
use LiveUX\PageBuilderBundle\Storage\DoctrineDbalStorage;
use LiveUX\PageBuilderBundle\Storage\InMemoryStorage;
use LiveUX\PageBuilderBundle\Storage\JsonFileStorage;
use Psr\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Service\ResetInterface;

final class PageManager implements ResetInterface
{
    public const int MAX_SECTIONS = 60;
    public const int MAX_SECTION_NAME = 80;

    /** @var array<string, ?PageDocument> */
    private array $identityCache = [];

    public function __construct(
        private readonly PageStorageInterface $storage,
        private readonly EventDispatcherInterface $eventDispatcher,
    ) {
    }

    public function load(PageKey $key): ?PageDocument
    {
        $cacheKey = $key->toString();
        if (array_key_exists($cacheKey, $this->identityCache)) {
            return $this->identityCache[$cacheKey];
        }

        $doc = $this->storage->load($key);
        $this->identityCache[$cacheKey] = $doc;

        return $doc;
    }

    /**
     * Batch-loads multiple pages (single SQL IN query on DoctrineDbalStorage) and populates identity cache.
     *
     * @param list<PageKey> $keys
     *
     * @return array<string, PageDocument> Map of pageKey string => PageDocument
     */
    public function loadMany(array $keys): array
    {
        $result = [];
        $missing = [];
        foreach ($keys as $key) {
            $cacheKey = $key->toString();
            if (array_key_exists($cacheKey, $this->identityCache)) {
                if ($this->identityCache[$cacheKey] !== null) {
                    $result[$cacheKey] = $this->identityCache[$cacheKey];
                }
                continue;
            }
            $missing[$cacheKey] = $key;
        }

        if ($missing !== []) {
            if ($this->storage instanceof DoctrineDbalStorage) {
                $loaded = $this->storage->loadMany(array_values($missing));
                foreach ($missing as $cacheKey => $_key) {
                    $doc = $loaded[$cacheKey] ?? null;
                    $this->identityCache[$cacheKey] = $doc;
                    if ($doc !== null) {
                        $result[$cacheKey] = $doc;
                    }
                }
            } else {
                foreach ($missing as $cacheKey => $key) {
                    $doc = $this->storage->load($key);
                    $this->identityCache[$cacheKey] = $doc;
                    if ($doc !== null) {
                        $result[$cacheKey] = $doc;
                    }
                }
            }
        }

        return $result;
    }

    public function loadOrCreate(PageKey $key): PageDocument
    {
        return $this->load($key) ?? PageDocument::blank($key);
    }

    /**
     * Lightweight published-page summary list for link pickers (avoids full draft-block hydration on DBAL).
     *
     * @return list<array{key: PageKey, meta: array<string, mixed>}>
     */
    public function loadPublishedSummaries(): array
    {
        if ($this->storage instanceof DoctrineDbalStorage) {
            return $this->storage->loadPublishedSummaries();
        }

        $summaries = [];
        foreach ($this->listPages() as $key) {
            $doc = $this->load($key);
            if ($doc !== null && $doc->effectivePublishedBlocks() !== null) {
                $summaries[] = ['key' => $key, 'meta' => $doc->effectivePublishedMeta()];
            }
        }

        return $summaries;
    }

    public function delete(PageKey $key): void
    {
        $this->storage->delete($key);
        unset($this->identityCache[$key->toString()]);
    }

    /**
     * @param list<BlockInstance>       $draftBlocks
     * @param array<string, mixed>|null $draftMeta
     */
    public function saveDraft(PageKey $key, array $draftBlocks, ?int $expectedVersion = null, ?string $updatedBy = null, ?array $draftMeta = null): PageDocument
    {
        $doc = $this->remember($this->storage->saveDraft($key, $draftBlocks, $expectedVersion, $updatedBy, $draftMeta));
        $this->eventDispatcher->dispatch(new PageDraftSavedEvent($doc));

        return $doc;
    }

    /**
     * @param list<BlockInstance>|null  $draftBlocks
     * @param array<string, mixed>|null $meta
     */
    public function publish(
        PageKey $key,
        ?string $publishedBy = null,
        string $note = '',
        ?array $draftBlocks = null,
        ?int $expectedVersion = null,
        ?array $meta = null,
        bool $keepDraft = false,
    ): PageDocument {
        $doc = $this->remember($this->storage->publish($key, $publishedBy, $note, $draftBlocks, $expectedVersion, $meta, $keepDraft));
        $this->eventDispatcher->dispatch(new PagePublishedEvent($doc));

        return $doc;
    }

    /**
     * Saves the given blocks as draft and freezes them as a snapshot that goes live at $publishAt.
     *
     * @param list<BlockInstance>       $blocks
     * @param array<string, mixed>|null $meta
     */
    public function schedulePublish(PageKey $key, DateTimeImmutable $publishAt, array $blocks, ?array $meta = null, ?string $by = null, ?int $expectedVersion = null): PageDocument
    {
        // Bypass identityCache so worker processes do not inherit stale draftMeta
        $normalizedMeta = $meta !== null ? PageMeta::normalize($meta) : ($this->storage->load($key)?->draftMeta ?? []);
        $doc = $this->remember($this->storage->saveSchedule(
            $key,
            new PageSchedule($publishAt, $blocks, $normalizedMeta, $by),
            $expectedVersion,
            $by,
            $blocks,
            $normalizedMeta,
        ));
        $this->eventDispatcher->dispatch(new PageDraftSavedEvent($doc));

        return $doc;
    }

    public function cancelSchedule(PageKey $key, ?int $expectedVersion = null, ?string $by = null): PageDocument
    {
        $doc = $this->remember($this->storage->saveSchedule($key, null, $expectedVersion, $by));
        $this->eventDispatcher->dispatch(new PageDraftSavedEvent($doc));

        return $doc;
    }

    /**
     * Formally promotes due scheduled snapshots (creates a revision, fires PagePublishedEvent).
     * Visitors already see a due snapshot at its exact time; this just makes it permanent.
     *
     * @param ?array<string, string> $failures Optional out-parameter collecting failed pageKey => error message
     *
     * @return list<PageKey> pages that were published
     */
    public function publishDueSchedules(?DateTimeImmutable $now = null, ?PageKey $only = null, ?array &$failures = null): array
    {
        $now ??= new DateTimeImmutable();
        $published = [];
        $candidates = $this->loadScheduleCandidates($only);

        foreach ($candidates as $doc) {
            if ($doc->schedule === null || !$doc->schedule->isDue($now)) {
                continue;
            }

            try {
                $this->publish(
                    $doc->key,
                    $doc->schedule->scheduledBy ?? 'scheduler',
                    'Scheduled publish',
                    $doc->schedule->blocks,
                    $doc->version,
                    $doc->schedule->meta,
                    true,
                );
                $published[] = $doc->key;
            } catch (PageConflictException) {
                // Skip concurrently modified page; next scheduler tick will retry cleanly.
            } catch (\Throwable $e) {
                if (is_array($failures)) {
                    $failures[$doc->key->toString()] = $e->getMessage();
                }
            }
        }

        return $published;
    }

    /**
     * Copies a page's current draft and meta to another code/locale/theme as a new draft.
     *
     * @param callable(BlockInstance): BlockInstance|null $blockTransform
     */
    public function copyPage(PageKey $from, PageKey $to, ?string $by = null, ?callable $blockTransform = null): PageDocument
    {
        if ($from->toString() === $to->toString()) {
            throw new PageBuilderException('Source and target page are the same.');
        }

        $source = $this->load($from);
        if ($source === null) {
            throw new PageBuilderException(sprintf('Source page "%s" does not exist.', $from->toString()));
        }
        if ($this->load($to) !== null) {
            throw new PageBuilderException(sprintf('Target page "%s" already exists. Choose another code, locale, or theme.', $to->toString()));
        }

        $blocks = $blockTransform !== null
            ? array_map($blockTransform, $source->draftBlocks)
            : $source->draftBlocks;

        try {
            return $this->saveDraft($to, $blocks, 0, $by, $source->draftMeta);
        } catch (PageConflictException) {
            throw new PageBuilderException(sprintf('Target page "%s" already exists. Choose another code, locale, or theme.', $to->toString()));
        }
    }

    /**
     * Reusable block library ("Saved Sections"), stored in one internal document.
     * Each section's display name lives in the block's note field.
     *
     * @return list<BlockInstance>
     */
    public function listSections(): array
    {
        return $this->load(PageKey::sections())?->draftBlocks ?? [];
    }

    public function saveSection(BlockInstance $block, string $name, ?string $by = null): BlockInstance
    {
        unset($this->identityCache[PageKey::sections()->toString()]);
        $doc = $this->load(PageKey::sections());
        $sections = $doc?->draftBlocks ?? [];
        if (count($sections) >= self::MAX_SECTIONS) {
            throw new PageBuilderException(sprintf('The section library is full (max %d). Delete an old section first.', self::MAX_SECTIONS));
        }

        $existingIds = array_map(static fn (BlockInstance $b): string => $b->id, $sections);
        $label = mb_substr(trim($name), 0, self::MAX_SECTION_NAME);
        $raw = $block->toArray();
        if (($raw['id'] ?? '') === '' || in_array($raw['id'], $existingIds, true)) {
            $raw['id'] = 'sec_' . bin2hex(random_bytes(6));
        }
        $raw['note'] = $label !== '' ? $label : $block->type;
        $section = BlockInstance::fromArray($raw);
        $sections[] = $section;

        $this->saveDraft(PageKey::sections(), $sections, $doc?->version ?? 0, $by);

        return $section;
    }

    public function deleteSection(string $sectionId, ?string $by = null): void
    {
        unset($this->identityCache[PageKey::sections()->toString()]);
        $doc = $this->load(PageKey::sections());
        if ($doc === null) {
            return;
        }
        $remaining = array_values(array_filter($doc->draftBlocks, static fn (BlockInstance $b): bool => $b->id !== $sectionId));
        if (count($remaining) === count($doc->draftBlocks)) {
            return;
        }
        $this->saveDraft(PageKey::sections(), $remaining, $doc->version, $by);
    }

    /**
     * @return list<Revision>
     */
    public function listRevisions(PageKey $key, int $limit = 20, bool $includeBlocks = true): array
    {
        if (!$includeBlocks && ($this->storage instanceof DoctrineDbalStorage || $this->storage instanceof JsonFileStorage)) {
            return $this->storage->listRevisions($key, $limit, false);
        }

        return $this->storage->listRevisions($key, $limit);
    }

    public function findRevision(PageKey $key, string $revisionId): ?Revision
    {
        if ($this->storage instanceof DoctrineDbalStorage || $this->storage instanceof JsonFileStorage) {
            return $this->storage->findRevision($key, $revisionId);
        }

        foreach ($this->storage->listRevisions($key, PHP_INT_MAX) as $revision) {
            if ($revision->id === $revisionId) {
                return $revision;
            }
        }

        return null;
    }

    public function restoreRevision(PageKey $key, string $revisionId, ?string $restoredBy = null, ?int $expectedVersion = null): PageDocument
    {
        $restored = ($expectedVersion !== null && ($this->storage instanceof DoctrineDbalStorage || $this->storage instanceof JsonFileStorage || $this->storage instanceof InMemoryStorage))
            ? $this->storage->restoreRevision($key, $revisionId, $restoredBy, $expectedVersion)
            : $this->storage->restoreRevision($key, $revisionId, $restoredBy);
        $doc = $this->remember($restored);
        $this->eventDispatcher->dispatch(new PageDraftSavedEvent($doc));

        return $doc;
    }

    /**
     * User-facing pages only (internal documents such as the section library are excluded).
     *
     * @return list<PageKey>
     */
    public function listPages(): array
    {
        return array_values(array_filter($this->storage->listPages(), static fn (PageKey $k): bool => !$k->isInternal()));
    }

    /**
     * @return list<ReferenceUsage>
     */
    public function findUsages(string $refType, string $refId, bool $prefixMatch = false): array
    {
        return $this->storage->findUsages($refType, $refId, $prefixMatch);
    }

    public function reset(): void
    {
        $this->identityCache = [];
    }

    private function remember(PageDocument $doc): PageDocument
    {
        $this->identityCache[$doc->key->toString()] = $doc;

        return $doc;
    }

    /**
     * @return list<PageDocument>
     */
    private function loadScheduleCandidates(?PageKey $only): array
    {
        if ($only !== null) {
            $single = $this->storage->load($only);

            return $single !== null ? [$single] : [];
        }

        if ($this->storage instanceof DoctrineDbalStorage) {
            return $this->storage->loadScheduledDocuments();
        }

        $docs = [];
        foreach ($this->storage->listPages() as $key) {
            $doc = $this->storage->load($key);
            if ($doc !== null && $doc->schedule !== null) {
                $docs[] = $doc;
            }
        }

        return $docs;
    }
}
