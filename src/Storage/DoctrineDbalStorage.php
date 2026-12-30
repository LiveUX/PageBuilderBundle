<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Storage;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\TableExistsException;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;
use Exception;
use LiveUX\PageBuilderBundle\Contract\PageStorageInterface;
use LiveUX\PageBuilderBundle\Exception\PageBuilderException;
use LiveUX\PageBuilderBundle\Exception\PageConflictException;
use LiveUX\PageBuilderBundle\Model\BlockInstance;
use LiveUX\PageBuilderBundle\Model\PageDocument;
use LiveUX\PageBuilderBundle\Model\PageKey;
use LiveUX\PageBuilderBundle\Model\PageMeta;
use LiveUX\PageBuilderBundle\Model\PageSchedule;
use LiveUX\PageBuilderBundle\Model\ReferenceUsage;
use LiveUX\PageBuilderBundle\Model\Revision;

/**
 * Zero-ORM-entity Doctrine DBAL storage with optimistic locking, row locks,
 * bounded revision history, reference index, and zero-overhead lazy schema creation.
 *
 * Page meta and pending schedules live inside the existing JSON columns (versioned envelope),
 * so upgrading needs no schema migration and legacy rows (plain block lists) still load.
 */
final class DoctrineDbalStorage implements PageStorageInterface
{
    private const int MAX_REVISIONS_PER_PAGE = 50;
    private const int PAYLOAD_VERSION = 2;

    private bool $schemaEnsured = false;

    public function __construct(
        private readonly Connection $connection,
        private readonly string $tablePrefix = 'liveux_pb_',
        private readonly bool $autoCreateTables = true,
        private readonly ?ReferenceExtractor $referenceExtractor = null,
    ) {
        if (preg_match('/^[a-zA-Z0-9_]+$/', $this->tablePrefix) !== 1) {
            throw new PageBuilderException(sprintf('Invalid PageBuilder table prefix "%s".', $this->tablePrefix));
        }
    }

    /**
     * @throws Exception
     */
    public function load(PageKey $key): ?PageDocument
    {
        return $this->withSchemaFallback(function () use ($key): ?PageDocument {
            $row = $this->connection->fetchAssociative(
                sprintf('SELECT * FROM %s WHERE page_key = :key', $this->pagesTable()),
                ['key' => $key->toString()],
            );

            return is_array($row) ? $this->hydrateDocument($row) : null;
        });
    }

    /**
     * Batch-loads multiple page documents in a single SQL query.
     *
     * @param list<PageKey> $keys
     *
     * @return array<string, PageDocument> Map of pageKey string => PageDocument
     *
     * @throws Exception
     */
    public function loadMany(array $keys): array
    {
        $keyStrings = [];
        foreach ($keys as $key) {
            $str = $key->toString();
            $keyStrings[$str] = $str;
        }
        if ($keyStrings === []) {
            return [];
        }

        return $this->withSchemaFallback(function () use ($keyStrings): array {
            $docs = [];
            foreach (array_chunk(array_values($keyStrings), 500) as $chunk) {
                $rows = $this->connection->fetchAllAssociative(
                    sprintf('SELECT * FROM %s WHERE page_key IN (:keys)', $this->pagesTable()),
                    ['keys' => $chunk],
                    ['keys' => ArrayParameterType::STRING],
                );

                foreach ($rows as $row) {
                    $doc = $this->hydrateDocument($row);
                    $docs[$doc->key->toString()] = $doc;
                }
            }

            return $docs;
        });
    }

    /**
     * @throws Exception
     */
    public function saveDraft(PageKey $key, array $draftBlocks, ?int $expectedVersion = null, ?string $updatedBy = null, ?array $draftMeta = null): PageDocument
    {
        return $this->mutate($key, $expectedVersion, static fn (PageDocument $base): PageDocument => $base->withDraft(
            $draftBlocks,
            $draftMeta,
            $base->version + 1,
            new DateTimeImmutable(),
            $updatedBy,
        ));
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
        return $this->mutate($key, $expectedVersion, function (PageDocument $base) use ($publishedBy, $note, $draftBlocks, $meta, $keepDraft): PageDocument {
            $now = new DateTimeImmutable();
            $blocks = $draftBlocks ?? $base->draftBlocks;
            $doc = $base->withPublished($blocks, $meta ?? $base->draftMeta, $base->version + 1, $now, $publishedBy, $keepDraft);

            $this->connection->insert($this->revisionsTable(), [
                'id' => 'rev_' . bin2hex(random_bytes(8)),
                'page_key' => $doc->key->toString(),
                'version' => $doc->version,
                'blocks_json' => $this->encodeBlocks($blocks),
                'created_at' => $now->format('Y-m-d H:i:s'),
                'created_by' => $publishedBy !== null ? mb_substr($publishedBy, 0, 120) : null,
                'note' => mb_substr($note, 0, 255),
            ]);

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
        return $this->mutate($key, $expectedVersion, static function (PageDocument $base) use ($schedule, $updatedBy, $draftBlocks, $draftMeta): PageDocument {
            $now = new DateTimeImmutable();
            $nextVersion = $base->version + 1;
            $effectiveBase = $draftBlocks !== null
                ? $base->withDraft($draftBlocks, $draftMeta, $nextVersion, $now, $updatedBy)
                : $base;
            $resolvedSchedule = ($draftMeta === null && $schedule !== null && $schedule->meta === [])
                ? new PageSchedule($schedule->publishAt, $schedule->blocks, $effectiveBase->draftMeta, $schedule->scheduledBy)
                : $schedule;

            return $effectiveBase->withSchedule($resolvedSchedule, $nextVersion, $now, $updatedBy);
        });
    }

    /**
     * @throws Exception
     */
    public function delete(PageKey $key): void
    {
        $this->withSchemaFallback(fn (): mixed => $this->connection->transactional(function () use ($key): void {
            $id = $key->toString();
            // Lock pages row before child tables to match mutate() lock order and avoid deadlocks
            $this->loadForUpdate($key);
            $this->connection->delete($this->referencesTable(), ['page_key' => $id]);
            $this->connection->delete($this->revisionsTable(), ['page_key' => $id]);
            $this->connection->delete($this->pagesTable(), ['page_key' => $id]);
        }));
    }

    /**
     * @throws Exception
     */
    public function findRevision(PageKey $key, string $revisionId): ?Revision
    {
        return $this->withSchemaFallback(function () use ($key, $revisionId): ?Revision {
            $row = $this->connection->fetchAssociative(
                sprintf('SELECT id, version, blocks_json, created_at, created_by, note FROM %s WHERE id = :id AND page_key = :key', $this->revisionsTable()),
                ['id' => $revisionId, 'key' => $key->toString()],
            );
            if (!is_array($row)) {
                return null;
            }

            return new Revision(
                id: (string) $row['id'],
                pageKey: $key,
                version: (int) $row['version'],
                blocks: $this->decodeBlocks((string) ($row['blocks_json'] ?? '[]')),
                createdAt: $this->parseDbDateOrNow($row['created_at'] ?? null),
                createdBy: is_string($row['created_by']) ? $row['created_by'] : null,
                note: (string) ($row['note'] ?? ''),
            );
        });
    }

    /**
     * Loads only pages that currently hold a pending schedule envelope (avoids 1+N full-table cron scans).
     *
     * @return list<PageDocument>
     *
     * @throws Exception
     */
    public function loadScheduledDocuments(): array
    {
        return $this->withSchemaFallback(function (): array {
            $rows = $this->connection->fetchAllAssociative(
                sprintf("SELECT * FROM %s WHERE draft_json LIKE :needle", $this->pagesTable()),
                ['needle' => '%"publishAt"%'],
            );

            $docs = [];
            foreach ($rows as $row) {
                $doc = $this->hydrateDocument($row);
                if ($doc->schedule !== null) {
                    $docs[] = $doc;
                }
            }

            return $docs;
        });
    }

    /**
     * @throws Exception
     */
    public function listRevisions(PageKey $key, int $limit = 20, bool $includeBlocks = true): array
    {
        return $this->withSchemaFallback(function () use ($key, $limit, $includeBlocks): array {
            $columns = $includeBlocks
                ? 'id, version, blocks_json, created_at, created_by, note'
                : 'id, version, created_at, created_by, note';

            $boundedLimit = min(self::MAX_REVISIONS_PER_PAGE, max(1, $limit));
            $rows = $this->connection->fetchAllAssociative(
                sprintf('SELECT %s FROM %s WHERE page_key = :key ORDER BY created_at DESC, version DESC LIMIT %d', $columns, $this->revisionsTable(), $boundedLimit),
                ['key' => $key->toString()],
            );

            $revisions = [];
            foreach ($rows as $row) {
                $revisions[] = new Revision(
                    id: (string) $row['id'],
                    pageKey: $key,
                    version: (int) $row['version'],
                    blocks: $includeBlocks ? $this->decodeBlocks((string) ($row['blocks_json'] ?? '[]')) : [],
                    createdAt: $this->parseDbDateOrNow($row['created_at'] ?? null),
                    createdBy: is_string($row['created_by']) ? $row['created_by'] : null,
                    note: (string) ($row['note'] ?? ''),
                );
            }

            return $revisions;
        });
    }

    /**
     * @throws Exception
     */
    public function restoreRevision(PageKey $key, string $revisionId, ?string $restoredBy = null, ?int $expectedVersion = null): PageDocument
    {
        return $this->withSchemaFallback(function () use ($key, $revisionId, $restoredBy, $expectedVersion): PageDocument {
            $row = $this->connection->fetchAssociative(
                sprintf('SELECT blocks_json FROM %s WHERE id = :id AND page_key = :key', $this->revisionsTable()),
                ['id' => $revisionId, 'key' => $key->toString()],
            );

            if (!is_array($row)) {
                throw new PageBuilderException(sprintf('Revision "%s" not found for page "%s".', $revisionId, $key->toString()));
            }

            return $this->saveDraft($key, $this->decodeBlocks((string) $row['blocks_json']), $expectedVersion, $restoredBy);
        });
    }

    /**
     * Lightweight summary projection for published public pages (avoids loading/hydrating draft blocks).
     *
     * @return list<array{key: PageKey, meta: array<string, mixed>}>
     *
     * @throws Exception
     */
    public function loadPublishedSummaries(): array
    {
        return $this->withSchemaFallback(function (): array {
            $rows = $this->connection->fetchAllAssociative(
                sprintf(
                    "SELECT page_key, published_json, CASE WHEN draft_json LIKE :schedHintSelect THEN draft_json ELSE NULL END AS draft_json FROM %s WHERE (published_json IS NOT NULL OR draft_json LIKE :schedHintWhere) AND code NOT LIKE :internalPrefix ESCAPE '!' ORDER BY page_key ASC",
                    $this->pagesTable(),
                ),
                [
                    'internalPrefix' => '!_!_%',
                    'schedHintSelect' => '%"publishAt"%',
                    'schedHintWhere' => '%"publishAt"%',
                ],
            );

            $now = new \DateTimeImmutable();
            $summaries = [];
            foreach ($rows as $row) {
                if (!is_string($row['page_key'] ?? null)) {
                    continue;
                }
                $key = PageKey::fromString($row['page_key']);
                if ($key->isInternal()) {
                    continue;
                }

                $draftJson = is_string($row['draft_json'] ?? null) ? $row['draft_json'] : '';
                if ($draftJson !== '' && str_contains($draftJson, '"publishAt"')) {
                    $draftDecoded = json_decode($draftJson, true, 64);
                    if (is_array($draftDecoded) && !array_is_list($draftDecoded) && isset($draftDecoded['__pb'])) {
                        $schedule = PageSchedule::fromArray($draftDecoded['schedule'] ?? null);
                        if ($schedule !== null && $schedule->isDue($now)) {
                            $summaries[] = ['key' => $key, 'meta' => $schedule->meta];
                            continue;
                        }
                    }
                }

                if (!is_string($row['published_json'] ?? null)) {
                    continue;
                }
                $decoded = json_decode($row['published_json'], true, 64);
                if (!is_array($decoded)) {
                    continue;
                }
                $isEnvelope = !array_is_list($decoded) && isset($decoded['__pb']);
                $meta = $isEnvelope && is_array($decoded['meta'] ?? null)
                    ? PageMeta::normalize($decoded['meta'])
                    : [];
                $summaries[] = ['key' => $key, 'meta' => $meta];
            }

            return $summaries;
        });
    }

    public function listPages(): array
    {
        return $this->withSchemaFallback(function (): array {
            $rows = $this->connection->fetchFirstColumn(sprintf('SELECT page_key FROM %s ORDER BY page_key ASC', $this->pagesTable()));

            return array_values(array_map(static fn (mixed $k): PageKey => PageKey::fromString((string) $k), $rows));
        });
    }

    /**
     * @param list<string> $refIds
     *
     * @return list<ReferenceUsage>
     */
    public function findUsagesMany(string $refType, array $refIds, bool $prefixMatch = false): array
    {
        $unique = array_values(array_unique(array_filter($refIds, static fn (string $v): bool => $v !== '')));
        if ($unique === []) {
            return [];
        }

        return $this->withSchemaFallback(function () use ($refType, $unique, $prefixMatch): array {
            if (!$prefixMatch) {
                $truncatedIds = array_values(array_unique(array_map(
                    static fn (string $v): string => mb_substr($v, 0, 191),
                    $unique,
                )));
                $rows = $this->connection->fetchAllAssociative(
                    sprintf('SELECT page_key, status, block_id, block_type, ref_type, ref_id FROM %s WHERE ref_type = :type AND ref_id IN (:ids)', $this->referencesTable()),
                    ['type' => $refType, 'ids' => $truncatedIds],
                    ['ids' => ArrayParameterType::STRING],
                );
            } else {
                $clauses = [];
                $params = ['type' => $refType];
                foreach ($unique as $i => $rawId) {
                    $cleanBase = mb_substr(rtrim($rawId, '/'), 0, 191);
                    if ($cleanBase === '') {
                        continue;
                    }
                    $exactKey = 'exact_' . $i;
                    $params[$exactKey] = $cleanBase;
                    if (mb_strlen($cleanBase) >= 191) {
                        $clauses[] = sprintf('(ref_id = :%s)', $exactKey);
                    } else {
                        $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $cleanBase);
                        $prefixKey = 'prefix_' . $i;
                        $clauses[] = sprintf("(ref_id = :%s OR ref_id LIKE :%s ESCAPE '!')", $exactKey, $prefixKey);
                        $params[$prefixKey] = $escaped . '/%';
                    }
                }
                if ($clauses === []) {
                    return [];
                }
                $rows = $this->connection->fetchAllAssociative(
                    sprintf('SELECT page_key, status, block_id, block_type, ref_type, ref_id FROM %s WHERE ref_type = :type AND (%s)', $this->referencesTable(), implode(' OR ', $clauses)),
                    $params,
                );
            }

            return array_map(
                static fn (array $r): ReferenceUsage => new ReferenceUsage(
                    pageKey: (string) $r['page_key'],
                    status: (string) $r['status'],
                    blockId: (string) $r['block_id'],
                    blockType: (string) $r['block_type'],
                    refType: (string) $r['ref_type'],
                    refId: (string) $r['ref_id'],
                ),
                $rows,
            );
        });
    }

    public function findUsages(string $refType, string $refId, bool $prefixMatch = false): array
    {
        return $this->findUsagesMany($refType, $refId !== '' ? [$refId] : [], $prefixMatch);
    }

    public function ensureSchema(): void
    {
        if ($this->schemaEnsured || !$this->autoCreateTables) {
            return;
        }

        $schemaManager = $this->connection->createSchemaManager();

        if (!$schemaManager->tablesExist([$this->pagesTable()])) {
            $pages = new Table($this->pagesTable());
            $pages->addColumn('page_key', Types::STRING, ['length' => 191]);
            $pages->addColumn('code', Types::STRING, ['length' => 120]);
            $pages->addColumn('locale', Types::STRING, ['length' => 24]);
            $pages->addColumn('theme', Types::STRING, ['length' => 64]);
            $pages->addColumn('channel', Types::STRING, ['length' => 64]);
            $pages->addColumn('draft_json', Types::TEXT, ['length' => 16777215]);
            $pages->addColumn('published_json', Types::TEXT, ['notnull' => false, 'length' => 16777215]);
            $pages->addColumn('version', Types::INTEGER, ['default' => 1]);
            $pages->addColumn('updated_at', Types::DATETIME_MUTABLE, ['notnull' => false]);
            $pages->addColumn('published_at', Types::DATETIME_MUTABLE, ['notnull' => false]);
            $pages->addColumn('updated_by', Types::STRING, ['length' => 120, 'notnull' => false]);
            $pages->setPrimaryKey(['page_key']);
            $pages->addIndex(['code', 'locale', 'theme', 'channel'], $this->indexName('pages_lookup'));
            $pages->addOption('engine', 'InnoDB');
            try {
                $schemaManager->createTable($pages);
            } catch (TableExistsException) {
                // Concurrent first-boot request already created this table.
            }
        }

        if (!$schemaManager->tablesExist([$this->revisionsTable()])) {
            $rev = new Table($this->revisionsTable());
            $rev->addColumn('id', Types::STRING, ['length' => 40]);
            $rev->addColumn('page_key', Types::STRING, ['length' => 191]);
            $rev->addColumn('version', Types::INTEGER);
            $rev->addColumn('blocks_json', Types::TEXT, ['length' => 16777215]);
            $rev->addColumn('created_at', Types::DATETIME_MUTABLE);
            $rev->addColumn('created_by', Types::STRING, ['length' => 120, 'notnull' => false]);
            $rev->addColumn('note', Types::STRING, ['length' => 255, 'default' => '']);
            $rev->setPrimaryKey(['id']);
            $rev->addIndex(['page_key', 'created_at', 'version'], $this->indexName('rev_page'));
            $rev->addOption('engine', 'InnoDB');
            try {
                $schemaManager->createTable($rev);
            } catch (TableExistsException) {
                // Concurrent first-boot request already created this table.
            }
        }

        if (!$schemaManager->tablesExist([$this->referencesTable()])) {
            $ref = new Table($this->referencesTable());
            $ref->addColumn('id', Types::BIGINT, ['autoincrement' => true]);
            $ref->addColumn('page_key', Types::STRING, ['length' => 191]);
            $ref->addColumn('status', Types::STRING, ['length' => 16]);
            $ref->addColumn('block_id', Types::STRING, ['length' => 64]);
            $ref->addColumn('block_type', Types::STRING, ['length' => 120]);
            $ref->addColumn('ref_type', Types::STRING, ['length' => 48]);
            $ref->addColumn('ref_id', Types::STRING, ['length' => 191]);
            $ref->setPrimaryKey(['id']);
            $ref->addIndex(['ref_type', 'ref_id'], $this->indexName('ref_lookup'));
            $ref->addIndex(['page_key'], $this->indexName('ref_page'));
            $ref->addOption('engine', 'InnoDB');
            try {
                $schemaManager->createTable($ref);
            } catch (TableExistsException) {
                // Concurrent first-boot request already created this table.
            }
        }

        $this->schemaEnsured = true;
    }

    private function indexName(string $suffix): string
    {
        $prefix = substr(rtrim($this->tablePrefix, '_'), 0, 32);

        return substr('idx_' . $prefix . '_' . $suffix, 0, 63);
    }

    /**
     * Shared write path: row lock → optimistic version check → transform → persist → reference index.
     *
     * @param callable(PageDocument): PageDocument $transform
     *
     * @throws Exception
     */
    private function mutate(PageKey $key, ?int $expectedVersion, callable $transform, bool $pruneRevisions = false): PageDocument
    {
        return $this->withSchemaFallback(fn (): PageDocument => $this->connection->transactional(
            function () use ($key, $expectedVersion, $transform, $pruneRevisions): PageDocument {
                $existing = $this->loadForUpdate($key);
                $actualVersion = $existing?->version ?? 0;
                if ($expectedVersion !== null && $actualVersion !== $expectedVersion) {
                    throw new PageConflictException($key->toString(), $expectedVersion, $actualVersion);
                }

                $doc = $transform($existing ?? PageDocument::blank($key));
                $this->writeDocument($doc, $existing, $expectedVersion);
                if ($pruneRevisions) {
                    $this->pruneRevisions($key->toString());
                }
                $this->syncReferences($doc, $existing);

                return $doc;
            },
        ));
    }

    /**
     * @throws Exception
     */
    private function writeDocument(PageDocument $doc, ?PageDocument $existing, ?int $expectedVersion): void
    {
        $id = $doc->key->toString();
        $draftJson = $this->encodeDraftPayload($doc);
        if ($doc->publishedBlocks === null) {
            $publishedJson = null;
        } elseif ($doc->schedule === null && $doc->publishedBlocks === $doc->draftBlocks && $doc->publishedMeta === $doc->draftMeta) {
            $publishedJson = $draftJson;
        } else {
            $publishedJson = $this->encodePublishedPayload($doc);
        }

        $columns = [
            'draft_json' => $draftJson,
            'published_json' => $publishedJson,
            'version' => $doc->version,
            'updated_at' => ($doc->updatedAt ?? new DateTimeImmutable())->format('Y-m-d H:i:s'),
            'published_at' => $doc->publishedAt?->format('Y-m-d H:i:s'),
            'updated_by' => $doc->updatedBy !== null ? mb_substr($doc->updatedBy, 0, 120) : null,
        ];

        if ($existing === null) {
            try {
                $this->connection->insert($this->pagesTable(), [
                    'page_key' => $id,
                    'code' => $doc->key->code,
                    'locale' => $doc->key->locale,
                    'theme' => $doc->key->theme,
                    'channel' => $doc->key->channel,
                    ...$columns,
                ]);
            } catch (UniqueConstraintViolationException) {
                throw new PageConflictException($id, $expectedVersion ?? 0, 1);
            }

            return;
        }

        $criteria = ['page_key' => $id];
        if ($expectedVersion !== null) {
            $criteria['version'] = $expectedVersion;
        }
        $affected = $this->connection->update($this->pagesTable(), $columns, $criteria);
        if ($expectedVersion !== null && $affected === 0) {
            throw new PageConflictException($id, $expectedVersion, $existing->version);
        }
    }

    /**
     * Runs a storage operation with zero schema-check overhead on the happy path;
     * creates tables lazily on the first TableNotFoundException when autoCreateTables is enabled.
     *
     * @template T
     *
     * @param callable(): T $operation
     *
     * @return T
     */
    private function withSchemaFallback(callable $operation): mixed
    {
        try {
            return $operation();
        } catch (TableNotFoundException $e) {
            if (!$this->autoCreateTables || $this->schemaEnsured) {
                throw $e;
            }
            try {
                $this->ensureSchema();
            } catch (TableExistsException) {
                $this->schemaEnsured = true;
            }

            return $operation();
        }
    }

    /**
     * Loads a page row with row-level write lock inside an active transaction (non-SQLite platforms).
     *
     * @throws Exception
     */
    private function loadForUpdate(PageKey $key): ?PageDocument
    {
        $sql = sprintf('SELECT * FROM %s WHERE page_key = :key', $this->pagesTable());
        if (!$this->connection->getDatabasePlatform() instanceof SQLitePlatform) {
            $sql .= ' FOR UPDATE';
        }

        $row = $this->connection->fetchAssociative($sql, ['key' => $key->toString()]);

        return is_array($row) ? $this->hydrateDocument($row) : null;
    }

    private function pruneRevisions(string $pageKey): void
    {
        $keepIds = array_values(array_map(
            static fn (mixed $v): string => (string) $v,
            $this->connection->fetchFirstColumn(
                sprintf('SELECT id FROM %s WHERE page_key = :key ORDER BY created_at DESC, version DESC LIMIT %d', $this->revisionsTable(), self::MAX_REVISIONS_PER_PAGE),
                ['key' => $pageKey],
            ),
        ));

        if (count($keepIds) < self::MAX_REVISIONS_PER_PAGE) {
            return;
        }

        $this->connection->executeStatement(
            sprintf('DELETE FROM %s WHERE page_key = :key AND id NOT IN (:keepIds)', $this->revisionsTable()),
            ['key' => $pageKey, 'keepIds' => $keepIds],
            ['keepIds' => ArrayParameterType::STRING],
        );
    }

    private function syncReferences(PageDocument $doc, ?PageDocument $previous = null): void
    {
        if ($this->referenceExtractor === null) {
            return;
        }

        $usages = $this->referenceExtractor->extractDocument($doc);
        if (
            $previous !== null
            && $this->canonicalUsageTuples($usages) === $this->canonicalUsageTuples($this->referenceExtractor->extractDocument($previous))
        ) {
            return;
        }

        $this->connection->delete($this->referencesTable(), ['page_key' => mb_substr($doc->key->toString(), 0, 191)]);
        if ($usages === []) {
            return;
        }

        foreach (array_chunk($usages, 100) as $chunk) {
            $placeholders = [];
            $params = [];
            foreach ($chunk as $u) {
                $placeholders[] = '(?, ?, ?, ?, ?, ?)';
                $params[] = mb_substr($u->pageKey, 0, 191);
                $params[] = mb_substr($u->status, 0, 16);
                $params[] = mb_substr($u->blockId, 0, 64);
                $params[] = mb_substr($u->blockType, 0, 120);
                $params[] = mb_substr($u->refType, 0, 48);
                $params[] = mb_substr($u->refId, 0, 191);
            }

            $this->connection->executeStatement(
                sprintf(
                    'INSERT INTO %s (page_key, status, block_id, block_type, ref_type, ref_id) VALUES %s',
                    $this->referencesTable(),
                    implode(', ', $placeholders),
                ),
                $params,
            );
        }
    }

    /**
     * @param list<ReferenceUsage> $usages
     *
     * @return list<array{0: string, 1: string, 2: string, 3: string, 4: string, 5: string}>
     */
    private function canonicalUsageTuples(array $usages): array
    {
        return array_map(
            static fn (ReferenceUsage $u): array => [
                mb_substr($u->pageKey, 0, 191),
                mb_substr($u->status, 0, 16),
                mb_substr($u->blockId, 0, 64),
                mb_substr($u->blockType, 0, 120),
                mb_substr($u->refType, 0, 48),
                mb_substr($u->refId, 0, 191),
            ],
            $usages,
        );
    }

    /**
     * @param array<string, mixed> $row
     *
     * @throws Exception
     */
    private function hydrateDocument(array $row): PageDocument
    {
        $draftJson = (string) $row['draft_json'];
        $draft = $this->decodePayload($draftJson);
        $publishedRaw = $row['published_json'] ?? null;
        if (!is_string($publishedRaw)) {
            $published = null;
        } elseif ($publishedRaw === $draftJson) {
            $published = $draft;
        } else {
            $published = $this->decodePayload($publishedRaw);
        }

        return new PageDocument(
            key: PageKey::fromString((string) $row['page_key']),
            draftBlocks: $draft['blocks'],
            publishedBlocks: $published['blocks'] ?? null,
            version: (int) $row['version'],
            updatedAt: $this->parseDbDateOrNull($row['updated_at'] ?? null),
            publishedAt: $this->parseDbDateOrNull($row['published_at'] ?? null),
            updatedBy: is_string($row['updated_by']) ? $row['updated_by'] : null,
            draftMeta: $draft['meta'],
            publishedMeta: $published['meta'] ?? [],
            schedule: $draft['schedule'],
        );
    }

    private function parseDbDateOrNull(mixed $value): ?DateTimeImmutable
    {
        if (!is_string($value)) {
            return null;
        }

        $trimmed = trim($value);
        if ($trimmed === '' || preg_match('/^\d{4}-\d{2}-\d{2}(?:[T ]\d{2}:\d{2}(?::\d{2}(?:\.\d{1,6})?)?(?:Z|[+-]\d{2}:?\d{2})?)?$/i', $trimmed) !== 1) {
            return null;
        }

        try {
            $dt = new DateTimeImmutable($trimmed);
        } catch (\Throwable) {
            return null;
        }

        $errors = DateTimeImmutable::getLastErrors();
        if (is_array($errors) && (($errors['warning_count'] ?? 0) > 0 || ($errors['error_count'] ?? 0) > 0)) {
            return null;
        }

        return $dt;
    }

    private function parseDbDateOrNow(mixed $value): DateTimeImmutable
    {
        return $this->parseDbDateOrNull($value) ?? new DateTimeImmutable();
    }

    /**
     * Pages without meta/schedule keep the legacy plain-list format (smaller, backward compatible).
     */
    private function encodeDraftPayload(PageDocument $doc): string
    {
        if ($doc->draftMeta === [] && $doc->schedule === null) {
            return $this->encodeBlocks($doc->draftBlocks);
        }

        return $this->encodeJson([
            '__pb' => self::PAYLOAD_VERSION,
            'blocks' => array_map(static fn (BlockInstance $b): array => $b->toArray(), $doc->draftBlocks),
            'meta' => $doc->draftMeta,
            'schedule' => $doc->schedule?->toArray(),
        ]);
    }

    private function encodePublishedPayload(PageDocument $doc): string
    {
        $blocks = $doc->publishedBlocks ?? [];
        if ($doc->publishedMeta === []) {
            return $this->encodeBlocks($blocks);
        }

        return $this->encodeJson([
            '__pb' => self::PAYLOAD_VERSION,
            'blocks' => array_map(static fn (BlockInstance $b): array => $b->toArray(), $blocks),
            'meta' => $doc->publishedMeta,
        ]);
    }

    /**
     * @return array{blocks: list<BlockInstance>, meta: array<string, mixed>, schedule: ?PageSchedule}
     */
    private function decodePayload(string $json): array
    {
        $decoded = json_decode($json, true, 64);
        if (!is_array($decoded)) {
            return ['blocks' => [], 'meta' => [], 'schedule' => null];
        }

        $isEnvelope = !array_is_list($decoded) && isset($decoded['__pb']);
        $rawBlocks = $isEnvelope ? ($decoded['blocks'] ?? []) : $decoded;

        $blocks = [];
        foreach (is_array($rawBlocks) ? $rawBlocks : [] as $item) {
            if (is_array($item)) {
                $blocks[] = BlockInstance::fromArray($item);
            }
        }

        return [
            'blocks' => $blocks,
            'meta' => $isEnvelope ? PageMeta::normalize($decoded['meta'] ?? []) : [],
            'schedule' => $isEnvelope ? PageSchedule::fromArray($decoded['schedule'] ?? null) : null,
        ];
    }

    /**
     * @param list<BlockInstance> $blocks
     */
    private function encodeBlocks(array $blocks): string
    {
        return $this->encodeJson(array_map(static fn (BlockInstance $b): array => $b->toArray(), $blocks));
    }

    /**
     * @param array<mixed> $data
     */
    private function encodeJson(array $data): string
    {
        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    }

    /**
     * @return list<BlockInstance>
     */
    private function decodeBlocks(string $json): array
    {
        return $this->decodePayload($json)['blocks'];
    }

    private function pagesTable(): string
    {
        return $this->tablePrefix . 'pages';
    }

    private function revisionsTable(): string
    {
        return $this->tablePrefix . 'revisions';
    }

    private function referencesTable(): string
    {
        return $this->tablePrefix . 'references';
    }
}
