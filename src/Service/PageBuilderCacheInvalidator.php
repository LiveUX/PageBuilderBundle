<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Service;

use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\TagAwareCacheInterface;

/**
 * Invalidates CacheableBlockInterface fragment caches by tag.
 *
 * Call it from your own entity listeners/handlers whenever data shown by a cached block changes,
 * e.g. $invalidator->invalidateTags(['products']) after saving a product.
 * Requires a tag-aware pool (liveux_page_builder.cache_pool); otherwise it is a safe no-op.
 */
final class PageBuilderCacheInvalidator
{
    /** Tag added to every cached PageBuilder fragment by convention. */
    public const string TAG_ALL_BLOCKS = 'pb_block';

    public function __construct(
        private readonly ?CacheInterface $cache = null,
    ) {
    }

    public function supportsTags(): bool
    {
        return $this->cache instanceof TagAwareCacheInterface;
    }

    /**
     * Normalizes a valid cache tag (allowing `:` and `/` namespace separators mapped to `_` for PSR-6 safety),
     * or returns null for malformed/unsafe tag strings.
     */
    public static function normalizeTag(mixed $rawTag): ?string
    {
        if (!is_string($rawTag)) {
            return null;
        }
        $trimmed = trim($rawTag);
        if ($trimmed === '' || preg_match('/^[A-Za-z0-9_.:\/-]+$/', $trimmed) !== 1) {
            return null;
        }

        return substr(strtr($trimmed, [':' => '_', '/' => '_']), 0, 128);
    }

    /**
     * @param list<string> $tags
     */
    public function invalidateTags(array $tags): bool
    {
        if (!$this->cache instanceof TagAwareCacheInterface) {
            return false;
        }

        $clean = [];
        foreach ($tags as $rawTag) {
            $normalized = self::normalizeTag($rawTag);
            if ($normalized !== null) {
                $clean[$normalized] = $normalized;
            }
        }

        if ($clean === []) {
            return false;
        }

        return $this->cache->invalidateTags(array_values($clean));
    }

    public function invalidateAllBlocks(): bool
    {
        return $this->invalidateTags([self::TAG_ALL_BLOCKS]);
    }
}
