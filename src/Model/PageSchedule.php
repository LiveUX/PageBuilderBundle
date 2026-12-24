<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Model;

use DateTimeImmutable;
use Throwable;

/**
 * A frozen snapshot that goes live automatically at $publishAt.
 * Editors may keep editing the draft afterwards without affecting the scheduled version.
 */
final readonly class PageSchedule
{
    /**
     * @param list<BlockInstance> $blocks
     * @param array<string, mixed> $meta
     */
    public function __construct(
        public DateTimeImmutable $publishAt,
        public array $blocks,
        public array $meta = [],
        public ?string $scheduledBy = null,
    ) {
    }

    public function isDue(DateTimeImmutable $now): bool
    {
        return $this->publishAt <= $now;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'publishAt' => $this->publishAt->format(DATE_ATOM),
            'blocks' => array_map(static fn (BlockInstance $b): array => $b->toArray(), $this->blocks),
            'meta' => $this->meta,
            'scheduledBy' => $this->scheduledBy,
        ];
    }

    public static function fromArray(mixed $raw): ?self
    {
        if (!is_array($raw) || !is_string($raw['publishAt'] ?? null)) {
            return null;
        }

        $trimmed = trim($raw['publishAt']);
        if ($trimmed === '' || preg_match('/^\d{4}-\d{2}-\d{2}(?:[T ]\d{2}:\d{2}(?::\d{2}(?:\.\d{1,6})?)?(?:Z|[+-]\d{2}:?\d{2})?)?$/i', $trimmed) !== 1) {
            return null;
        }

        try {
            $at = new DateTimeImmutable($trimmed);
        } catch (Throwable) {
            return null;
        }

        $errors = DateTimeImmutable::getLastErrors();
        if (is_array($errors) && (($errors['warning_count'] ?? 0) > 0 || ($errors['error_count'] ?? 0) > 0)) {
            return null;
        }

        $blocks = [];
        foreach (is_array($raw['blocks'] ?? null) ? $raw['blocks'] : [] as $item) {
            if (is_array($item)) {
                $blocks[] = BlockInstance::fromArray($item);
            }
        }

        return new self(
            publishAt: $at,
            blocks: $blocks,
            meta: PageMeta::normalize($raw['meta'] ?? []),
            scheduledBy: is_string($raw['scheduledBy'] ?? null) ? $raw['scheduledBy'] : null,
        );
    }
}
