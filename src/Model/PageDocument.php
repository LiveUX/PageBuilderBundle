<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Model;

use DateTimeImmutable;
use Throwable;

final readonly class PageDocument
{
    /**
     * @param list<BlockInstance>      $draftBlocks
     * @param list<BlockInstance>|null $publishedBlocks
     * @param array<string, mixed>     $draftMeta
     * @param array<string, mixed>     $publishedMeta
     */
    public function __construct(
        public PageKey $key,
        public array $draftBlocks = [],
        public ?array $publishedBlocks = null,
        public int $version = 1,
        public ?DateTimeImmutable $updatedAt = null,
        public ?DateTimeImmutable $publishedAt = null,
        public ?string $updatedBy = null,
        public array $draftMeta = [],
        public array $publishedMeta = [],
        public ?PageSchedule $schedule = null,
    ) {
    }

    /**
     * Base document for a page that does not exist yet (next save becomes version 1).
     */
    public static function blank(PageKey $key): self
    {
        return new self(key: $key, version: 0);
    }

    public function isScheduleDue(?DateTimeImmutable $now = null): bool
    {
        return $this->schedule !== null && $this->schedule->isDue($now ?? new DateTimeImmutable());
    }

    /**
     * Blocks visitors should see right now: a due scheduled snapshot goes live at its exact time,
     * even before the scheduler command has formally promoted it.
     *
     * @return list<BlockInstance>|null
     */
    public function effectivePublishedBlocks(?DateTimeImmutable $now = null): ?array
    {
        return $this->isScheduleDue($now) ? $this->schedule?->blocks : $this->publishedBlocks;
    }

    /**
     * @return array<string, mixed>
     */
    public function effectivePublishedMeta(?DateTimeImmutable $now = null): array
    {
        return $this->isScheduleDue($now) && $this->schedule !== null ? $this->schedule->meta : $this->publishedMeta;
    }

    public function hasLiveContent(?DateTimeImmutable $now = null): bool
    {
        $blocks = $this->effectivePublishedBlocks($now);

        return $blocks !== null && $blocks !== [];
    }

    /**
     * @param list<BlockInstance>       $blocks
     * @param array<string, mixed>|null $meta   null keeps the current draft meta
     */
    public function withDraft(array $blocks, ?array $meta, int $version, DateTimeImmutable $at, ?string $by): self
    {
        return new self(
            key: $this->key,
            draftBlocks: array_values($blocks),
            publishedBlocks: $this->publishedBlocks,
            version: $version,
            updatedAt: $at,
            publishedAt: $this->publishedAt,
            updatedBy: $by,
            draftMeta: $meta !== null ? PageMeta::normalize($meta) : $this->draftMeta,
            publishedMeta: $this->publishedMeta,
            schedule: $this->schedule,
        );
    }

    /**
     * Publishes $blocks/$meta. Clears any pending schedule (it has been superseded or fulfilled).
     * With $keepDraft the current draft stays untouched (used when a scheduled snapshot goes live).
     *
     * @param list<BlockInstance>  $blocks
     * @param array<string, mixed> $meta
     */
    public function withPublished(array $blocks, array $meta, int $version, DateTimeImmutable $at, ?string $by, bool $keepDraft = false): self
    {
        $cleanMeta = PageMeta::normalize($meta);

        return new self(
            key: $this->key,
            draftBlocks: $keepDraft ? $this->draftBlocks : array_values($blocks),
            publishedBlocks: array_values($blocks),
            version: $version,
            updatedAt: $at,
            publishedAt: $at,
            updatedBy: $by,
            draftMeta: $keepDraft ? $this->draftMeta : $cleanMeta,
            publishedMeta: $cleanMeta,
            schedule: null,
        );
    }

    public function withSchedule(?PageSchedule $schedule, int $version, DateTimeImmutable $at, ?string $by): self
    {
        return new self(
            key: $this->key,
            draftBlocks: $this->draftBlocks,
            publishedBlocks: $this->publishedBlocks,
            version: $version,
            updatedAt: $at,
            publishedAt: $this->publishedAt,
            updatedBy: $by,
            draftMeta: $this->draftMeta,
            publishedMeta: $this->publishedMeta,
            schedule: $schedule,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'key' => $this->key->toString(),
            'version' => $this->version,
            'draftBlocks' => array_map(static fn (BlockInstance $b): array => $b->toArray(), $this->draftBlocks),
            'publishedBlocks' => $this->publishedBlocks === null
                ? null
                : array_map(static fn (BlockInstance $b): array => $b->toArray(), $this->publishedBlocks),
            'draftMeta' => $this->draftMeta,
            'publishedMeta' => $this->publishedMeta,
            'schedule' => $this->schedule?->toArray(),
            'updatedAt' => $this->updatedAt?->format(DateTimeImmutable::ATOM),
            'publishedAt' => $this->publishedAt?->format(DateTimeImmutable::ATOM),
            'updatedBy' => $this->updatedBy,
        ];
    }

    /**
     * @param array<string, mixed> $raw
     */
    public static function fromArray(array $raw): self
    {
        return new self(
            key: PageKey::fromString(is_string($raw['key'] ?? null) ? $raw['key'] : 'home'),
            draftBlocks: self::parseBlocks($raw['draftBlocks'] ?? []) ?? [],
            publishedBlocks: self::parseBlocks($raw['publishedBlocks'] ?? null),
            version: is_int($raw['version'] ?? null) ? $raw['version'] : 1,
            updatedAt: self::parseDateOrNull($raw['updatedAt'] ?? null),
            publishedAt: self::parseDateOrNull($raw['publishedAt'] ?? null),
            updatedBy: is_string($raw['updatedBy'] ?? null) ? $raw['updatedBy'] : null,
            draftMeta: PageMeta::normalize($raw['draftMeta'] ?? []),
            publishedMeta: PageMeta::normalize($raw['publishedMeta'] ?? []),
            schedule: PageSchedule::fromArray($raw['schedule'] ?? null),
        );
    }

    /**
     * @return list<BlockInstance>|null
     */
    private static function parseBlocks(mixed $raw): ?array
    {
        if (!is_array($raw)) {
            return null;
        }

        $blocks = [];
        foreach ($raw as $blockRaw) {
            if (is_array($blockRaw)) {
                $blocks[] = BlockInstance::fromArray($blockRaw);
            }
        }

        return $blocks;
    }

    private static function parseDateOrNull(mixed $value): ?DateTimeImmutable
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
        } catch (Throwable) {
            return null;
        }

        $errors = DateTimeImmutable::getLastErrors();
        if (is_array($errors) && (($errors['warning_count'] ?? 0) > 0 || ($errors['error_count'] ?? 0) > 0)) {
            return null;
        }

        return $dt;
    }
}
