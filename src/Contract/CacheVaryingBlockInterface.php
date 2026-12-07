<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Contract;

use LiveUX\PageBuilderBundle\Model\BlockContext;

/**
 * Optional companion to CacheableBlockInterface for blocks whose HTML differs per audience
 * (customer group, currency, locale, A/B bucket, ...).
 *
 * Instead of disabling caching for logged-in users, return a short key describing the variant;
 * one cached fragment is stored per distinct key. Keep the number of variants small and NEVER
 * return a per-user value (e.g. user ID), otherwise the cache becomes useless and grows unbounded.
 */
interface CacheVaryingBlockInterface extends CacheableBlockInterface
{
    public function getCacheVaryKey(BlockContext $context): string;
}
