<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Contract;

use LiveUX\PageBuilderBundle\Model\BlockInstance;
use LiveUX\PageBuilderBundle\Model\PageDocument;
use LiveUX\PageBuilderBundle\Model\PageKey;
use LiveUX\PageBuilderBundle\Model\PageSchedule;
use LiveUX\PageBuilderBundle\Model\ReferenceUsage;
use LiveUX\PageBuilderBundle\Model\Revision;

interface PageStorageInterface
{
    public function load(PageKey $key): ?PageDocument;

    /**
     * @param list<BlockInstance>       $draftBlocks
     * @param array<string, mixed>|null $draftMeta   page SEO settings; null keeps the stored draft meta
     */
    public function saveDraft(PageKey $key, array $draftBlocks, ?int $expectedVersion = null, ?string $updatedBy = null, ?array $draftMeta = null): PageDocument;

    /**
     * Publishes the page. When $draftBlocks is provided, atomically saves the draft and publishes
     * in a single transaction/write (single version bump). Clears any pending schedule.
     *
     * @param list<BlockInstance>|null  $draftBlocks blocks to publish (null = current draft)
     * @param array<string, mixed>|null $meta        meta to publish (null = current draft meta)
     * @param bool                      $keepDraft   publish without overwriting the draft (scheduled go-live)
     */
    public function publish(
        PageKey $key,
        ?string $publishedBy = null,
        string $note = '',
        ?array $draftBlocks = null,
        ?int $expectedVersion = null,
        ?array $meta = null,
        bool $keepDraft = false,
    ): PageDocument;

    /**
     * Stores (or clears with null) a snapshot that goes live automatically at its publish time.
     * When $draftBlocks is provided, atomically updates the draft and schedule in a single write.
     *
     * @param list<BlockInstance>|null  $draftBlocks
     * @param array<string, mixed>|null $draftMeta
     */
    public function saveSchedule(
        PageKey $key,
        ?PageSchedule $schedule,
        ?int $expectedVersion = null,
        ?string $updatedBy = null,
        ?array $draftBlocks = null,
        ?array $draftMeta = null,
    ): PageDocument;

    /**
     * Permanently deletes a page document along with its revision history and reference index rows.
     */
    public function delete(PageKey $key): void;

    /**
     * @return list<Revision>
     */
    public function listRevisions(PageKey $key, int $limit = 20): array;

    public function restoreRevision(PageKey $key, string $revisionId, ?string $restoredBy = null): PageDocument;

    /**
     * @return list<PageKey>
     */
    public function listPages(): array;

    /**
     * @return list<ReferenceUsage>
     */
    public function findUsages(string $refType, string $refId, bool $prefixMatch = false): array;
}
