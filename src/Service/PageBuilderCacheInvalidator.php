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
     * @param list<string> $tags
     */
    public function invalidateTags(array $tags): bool
    {
        $clean = array_values(array_unique(array_filter(
            array_map(static fn (mixed $tag): string => is_string($tag) ? trim($tag) : '', $tags),
            static fn (string $tag): bool => $tag !== '' && preg_match('/^[A-Za-z0-9_.-]{1,128}$/', $tag) === 1,
        )));

        if ($clean === [] || !$this->cache instanceof TagAwareCacheInterface) {
            return false;
        }

        return $this->cache->invalidateTags($clean);
    }

    public function invalidateAllBlocks(): bool
    {
        return $this->invalidateTags([self::TAG_ALL_BLOCKS]);
    }
}
