<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Storage;

use DateTimeImmutable;
use Exception;
use LiveUX\PageBuilderBundle\Contract\PageStorageInterface;
use LiveUX\PageBuilderBundle\Exception\PageBuilderException;
use LiveUX\PageBuilderBundle\Exception\PageConflictException;
use LiveUX\PageBuilderBundle\Model\BlockInstance;
use LiveUX\PageBuilderBundle\Model\PageDocument;
use LiveUX\PageBuilderBundle\Model\PageKey;
use LiveUX\PageBuilderBundle\Model\PageSchedule;
use LiveUX\PageBuilderBundle\Model\Revision;

/**
 * Zero-database JSON file storage for quickstart, demos, and Git-versioned pages.
 */
final class JsonFileStorage implements PageStorageInterface
{
    public function __construct(
        private readonly string $storageDir,
        private readonly ?ReferenceExtractor $referenceExtractor = null,
    ) {
    }

    /**
     * @throws Exception
     */
    public function load(PageKey $key): ?PageDocument
    {
        $file = $this->pageFilePath($key);
        if (!is_file($file)) {
            return null;
        }

        return $this->withPageLock($key, fn (): ?PageDocument => $this->loadUnlocked($key), false);
    }

    /**
     * @throws Exception
     */
    public function saveDraft(PageKey $key, array $draftBlocks, ?int $expectedVersion = null, ?string $updatedBy = null, ?array $draftMeta = null): PageDocument
    {
        return $this->withPageLock($key, function () use ($key, $draftBlocks, $expectedVersion, $updatedBy, $draftMeta): PageDocument {
            $base = $this->baseFor($key, $expectedVersion);
            $doc = $base->withDraft($draftBlocks, $draftMeta, $base->version + 1, new DateTimeImmutable(), $updatedBy);
            $this->writeJson($this->pageFilePath($key), $doc->toArray());

            return $doc;
        }, true);
    }

    /**
     * @throws Exception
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
        return $this->withPageLock($key, function () use ($key, $publishedBy, $note, $draftBlocks, $expectedVersion, $meta, $keepDraft): PageDocument {
            $base = $this->baseFor($key, $expectedVersion);
            $now = new DateTimeImmutable();
            $blocks = $draftBlocks ?? $base->draftBlocks;
            $doc = $base->withPublished($blocks, $meta ?? $base->draftMeta, $base->version + 1, $now, $publishedBy, $keepDraft);

            $this->writeJson($this->pageFilePath($key), $doc->toArray());
            $this->appendRevision(new Revision(
                id: 'rev_' . bin2hex(random_bytes(6)),
                pageKey: $key,
                version: $doc->version,
                blocks: $blocks,
                createdAt: $now,
                createdBy: $publishedBy,
                note: mb_substr($note, 0, 255),
            ));

            return $doc;
        }, true);
    }

    /**
     * @throws Exception
     */
    public function saveSchedule(
        PageKey $key,
        ?PageSchedule $schedule,
        ?int $expectedVersion = null,
        ?string $updatedBy = null,
        ?array $draftBlocks = null,
        ?array $draftMeta = null,
    ): PageDocument {
        return $this->withPageLock($key, function () use ($key, $schedule, $expectedVersion, $updatedBy, $draftBlocks, $draftMeta): PageDocument {
            $base = $this->baseFor($key, $expectedVersion);
            $now = new DateTimeImmutable();
            $nextVersion = $base->version + 1;
            $effectiveBase = $draftBlocks !== null
                ? $base->withDraft($draftBlocks, $draftMeta, $nextVersion, $now, $updatedBy)
                : $base;
            $resolvedSchedule = ($draftMeta === null && $schedule !== null && $schedule->meta === [])
                ? new PageSchedule($schedule->publishAt, $schedule->blocks, $effectiveBase->draftMeta, $schedule->scheduledBy)
                : $schedule;
            $doc = $effectiveBase->withSchedule($resolvedSchedule, $nextVersion, $now, $updatedBy);
            $this->writeJson($this->pageFilePath($key), $doc->toArray());

            return $doc;
        }, true);
    }

    public function delete(PageKey $key): void
    {
        $this->withPageLock($key, function () use ($key): void {
            $pageFile = $this->pageFilePath($key);
            if (is_file($pageFile)) {
                @unlink($pageFile);
            }
            $revFile = $this->revisionFilePath($key);
            if (is_file($revFile)) {
                @unlink($revFile);
            }
        }, true);
    }

    /**
     * @throws Exception
     */
    public function listRevisions(PageKey $key, int $limit = 20, bool $includeBlocks = true): array
    {
        $file = $this->revisionFilePath($key);
        if (!is_file($file)) {
            return [];
        }

        return $this->withPageLock($key, function () use ($file, $key, $limit, $includeBlocks): array {
            if (!is_file($file)) {
                return [];
            }
            $rawJson = @file_get_contents($file);
            if (!is_string($rawJson)) {
                return [];
            }
            $decoded = json_decode($rawJson, true, 64);
            if (!is_array($decoded)) {
                return [];
            }

            $revisions = [];
            foreach (array_slice($decoded, 0, max(1, $limit)) as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $blocks = [];
                if ($includeBlocks) {
                    foreach (is_array($row['blocks'] ?? null) ? $row['blocks'] : [] as $bRaw) {
                        if (is_array($bRaw)) {
                            $blocks[] = BlockInstance::fromArray($bRaw);
                        }
                    }
                }
                $revisions[] = new Revision(
                    id: is_string($row['id'] ?? null) ? $row['id'] : '',
                    pageKey: $key,
                    version: is_int($row['version'] ?? null) ? $row['version'] : 1,
                    blocks: $blocks,
                    createdAt: $this->parseRevisionDate($row['createdAt'] ?? null),
                    createdBy: is_string($row['createdBy'] ?? null) ? $row['createdBy'] : null,
                    note: is_string($row['note'] ?? null) ? $row['note'] : '',
                );
            }

            return $revisions;
        }, false);
    }

    /**
     * Loads a single revision by ID without hydrating blocks for non-matching revisions.
     *
     * @throws Exception
     */
    public function findRevision(PageKey $key, string $revisionId): ?Revision
    {
        $file = $this->revisionFilePath($key);
        if (!is_file($file)) {
            return null;
        }

        return $this->withPageLock($key, function () use ($file, $key, $revisionId): ?Revision {
            if (!is_file($file)) {
                return null;
            }
            $rawJson = @file_get_contents($file);
            if (!is_string($rawJson)) {
                return null;
            }
            $decoded = json_decode($rawJson, true, 64);
            if (!is_array($decoded)) {
                return null;
            }

            foreach ($decoded as $row) {
                if (!is_array($row) || !is_string($row['id'] ?? null) || $row['id'] !== $revisionId) {
                    continue;
                }
                $blocks = [];
                foreach (is_array($row['blocks'] ?? null) ? $row['blocks'] : [] as $bRaw) {
                    if (is_array($bRaw)) {
                        $blocks[] = BlockInstance::fromArray($bRaw);
                    }
                }

                return new Revision(
                    id: $revisionId,
                    pageKey: $key,
                    version: is_int($row['version'] ?? null) ? $row['version'] : 1,
                    blocks: $blocks,
                    createdAt: $this->parseRevisionDate($row['createdAt'] ?? null),
                    createdBy: is_string($row['createdBy'] ?? null) ? $row['createdBy'] : null,
                    note: is_string($row['note'] ?? null) ? $row['note'] : '',
                );
            }

            return null;
        }, false);
    }

    private function parseRevisionDate(mixed $value): DateTimeImmutable
    {
        if (!is_string($value)) {
            return new DateTimeImmutable();
        }

        $trimmed = trim($value);
        if ($trimmed === '' || preg_match('/^\d{4}-\d{2}-\d{2}(?:[T ]\d{2}:\d{2}(?::\d{2}(?:\.\d{1,6})?)?(?:Z|[+-]\d{2}:?\d{2})?)?$/i', $trimmed) !== 1) {
            return new DateTimeImmutable();
        }

        try {
            $dt = new DateTimeImmutable($trimmed);
        } catch (\Throwable) {
            return new DateTimeImmutable();
        }

        $errors = DateTimeImmutable::getLastErrors();
        if (is_array($errors) && (($errors['warning_count'] ?? 0) > 0 || ($errors['error_count'] ?? 0) > 0)) {
            return new DateTimeImmutable();
        }

        return $dt;
    }

    /**
     * @throws Exception
     */
    public function restoreRevision(PageKey $key, string $revisionId, ?string $restoredBy = null, ?int $expectedVersion = null): PageDocument
    {
        $rev = $this->findRevision($key, $revisionId);
        if ($rev !== null) {
            return $this->saveDraft($key, $rev->blocks, $expectedVersion, $restoredBy);
        }

        throw new PageBuilderException(sprintf('Revision "%s" not found for page "%s".', $revisionId, $key->toString()));
    }

    /**
     * @throws Exception
     */
    public function listPages(): array
    {
        $pagesDir = $this->storageDir . '/pages';
        if (!is_dir($pagesDir)) {
            return [];
        }

        $keys = [];
        foreach (scandir($pagesDir) ?: [] as $file) {
            if (!str_ends_with($file, '.json')) {
                continue;
            }
            $decoded = $this->readLockedPageFile($pagesDir . '/' . $file, basename($file, '.json'));
            if (is_array($decoded) && is_string($decoded['key'] ?? null)) {
                $keys[] = PageKey::fromString($decoded['key']);
            }
        }

        usort($keys, static fn (PageKey $a, PageKey $b): int => strcmp($a->toString(), $b->toString()));

        return $keys;
    }

    /**
     * @param list<string> $refIds
     *
     * @return list<ReferenceUsage>
     *
     * @throws Exception
     */
    public function findUsagesMany(string $refType, array $refIds, bool $prefixMatch = false): array
    {
        $pagesDir = $this->storageDir . '/pages';
        if ($this->referenceExtractor === null || !is_dir($pagesDir)) {
            return [];
        }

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
        foreach (scandir($pagesDir) ?: [] as $file) {
            if (!str_ends_with($file, '.json')) {
                continue;
            }
            $decoded = $this->readLockedPageFile($pagesDir . '/' . $file, basename($file, '.json'));
            if (!is_array($decoded) || !is_string($decoded['key'] ?? null)) {
                continue;
            }
            $doc = PageDocument::fromArray($decoded);
            foreach ($this->referenceExtractor->extractDocument($doc) as $usage) {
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

    /**
     * @throws Exception
     */
    public function findUsages(string $refType, string $refId, bool $prefixMatch = false): array
    {
        return $this->findUsagesMany($refType, $refId !== '' ? [$refId] : [], $prefixMatch);
    }

    /**
     * @throws Exception
     */
    private function loadUnlocked(PageKey $key): ?PageDocument
    {
        $file = $this->pageFilePath($key);
        if (!is_file($file)) {
            return null;
        }

        $raw = file_get_contents($file);
        if (!is_string($raw)) {
            return null;
        }

        $decoded = json_decode($raw, true, 64);

        return is_array($decoded) ? PageDocument::fromArray($decoded) : null;
    }

    /**
     * @template T
     *
     * @param callable(): T $callback
     *
     * @return T
     */
    private function withPageLock(PageKey $key, callable $callback, bool $exclusive): mixed
    {
        $lockDir = $this->storageDir . '/locks';
        if (!is_dir($lockDir) && !@mkdir($lockDir, 0750, true) && !is_dir($lockDir)) {
            if ($exclusive) {
                throw new PageBuilderException(sprintf('Unable to create lock directory "%s".', $lockDir));
            }

            return $callback();
        }

        $fp = @fopen($lockDir . '/' . sha1($key->toString()) . '.lock', 'c');
        if ($fp === false) {
            if ($exclusive) {
                throw new PageBuilderException(sprintf('Unable to acquire lock handle for page "%s".', $key->toString()));
            }

            return $callback();
        }

        try {
            if (!flock($fp, $exclusive ? LOCK_EX : LOCK_SH)) {
                if ($exclusive) {
                    throw new PageBuilderException(sprintf('Unable to acquire lock for page "%s".', $key->toString()));
                }

                return $callback();
            }

            return $callback();
        } finally {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
    }

    /**
     * Reads a page JSON file under the same per-page lock file used by withPageLock()
     * so concurrent writers never expose a half-written or truncated document.
     *
     * @return array<mixed>|null
     */
    private function readLockedPageFile(string $path, string $hash): ?array
    {
        $lockDir = $this->storageDir . '/locks';
        $lockFp = is_dir($lockDir) ? @fopen($lockDir . '/' . $hash . '.lock', 'c') : false;
        if ($lockFp !== false) {
            flock($lockFp, LOCK_SH);
        }

        try {
            $raw = @file_get_contents($path);
            if (!is_string($raw) || $raw === '') {
                return null;
            }
            $decoded = json_decode($raw, true, 64);

            return is_array($decoded) ? $decoded : null;
        } finally {
            if ($lockFp !== false) {
                flock($lockFp, LOCK_UN);
                fclose($lockFp);
            }
        }
    }

    /**
     * @throws Exception
     */
    private function baseFor(PageKey $key, ?int $expectedVersion): PageDocument
    {
        $existing = $this->loadUnlocked($key);
        $actualVersion = $existing?->version ?? 0;
        if ($expectedVersion !== null && $actualVersion !== $expectedVersion) {
            throw new PageConflictException($key->toString(), $expectedVersion, $actualVersion);
        }

        return $existing ?? PageDocument::blank($key);
    }

    private function pageFilePath(PageKey $key): string
    {
        return $this->storageDir . '/pages/' . sha1($key->toString()) . '.json';
    }

    private function revisionFilePath(PageKey $key): string
    {
        return $this->storageDir . '/revisions/' . sha1($key->toString()) . '.json';
    }

    private function appendRevision(Revision $revision): void
    {
        $file = $this->revisionFilePath($revision->pageKey);
        $existing = is_file($file) ? json_decode((string) file_get_contents($file), true, 64) : [];
        if (!is_array($existing)) {
            $existing = [];
        }

        array_unshift($existing, [
            'id' => $revision->id,
            'version' => $revision->version,
            'blocks' => array_map(static fn (BlockInstance $b): array => $b->toArray(), $revision->blocks),
            'createdAt' => $revision->createdAt->format(DateTimeImmutable::ATOM),
            'createdBy' => $revision->createdBy,
            'note' => $revision->note,
        ]);

        $this->writeJson($file, array_slice($existing, 0, 50));
    }

    /**
     * @param array<string, mixed>|list<mixed> $data
     */
    private function writeJson(string $path, array $data): void
    {
        $dir = dirname($path);
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new PageBuilderException(sprintf('Unable to create storage directory "%s".', $dir));
        }

        $encoded = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        $tmp = $path . '.' . bin2hex(random_bytes(6)) . '.tmp';
        if (file_put_contents($tmp, $encoded, LOCK_EX) === false) {
            @unlink($tmp);

            throw new PageBuilderException(sprintf('Unable to write temporary file "%s".', $tmp));
        }
        @chmod($tmp, 0640);

        if (!@rename($tmp, $path)) {
            @unlink($tmp);
            $this->writeLockedFallback($path, $encoded);
            @chmod($path, 0640);
        }
    }

    /**
     * Acquires LOCK_EX before truncating the target file (avoids O_TRUNC race in file_put_contents).
     */
    private function writeLockedFallback(string $path, string $encoded): void
    {
        $fp = @fopen($path, 'c+b');
        if ($fp === false) {
            throw new PageBuilderException(sprintf('Unable to write storage file "%s".', $path));
        }

        try {
            if (!flock($fp, LOCK_EX) || !ftruncate($fp, 0) || !rewind($fp)) {
                throw new PageBuilderException(sprintf('Unable to write storage file "%s".', $path));
            }
            $written = fwrite($fp, $encoded);
            if ($written === false || $written !== strlen($encoded)) {
                throw new PageBuilderException(sprintf('Unable to write storage file "%s".', $path));
            }
            fflush($fp);
        } finally {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
    }
}
