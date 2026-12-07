<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Renderer;

use LiveUX\PageBuilderBundle\Block\BlockMetadata;
use LiveUX\PageBuilderBundle\Contract\BatchableBlockInterface;
use LiveUX\PageBuilderBundle\Contract\BlockUpgraderInterface;
use LiveUX\PageBuilderBundle\Contract\CacheableBlockInterface;
use LiveUX\PageBuilderBundle\Contract\CacheVaryingBlockInterface;
use LiveUX\PageBuilderBundle\Contract\SlotContainerInterface;
use LiveUX\PageBuilderBundle\Contract\TemplateResolverInterface;
use LiveUX\PageBuilderBundle\Contract\VisibilityRuleInterface;
use LiveUX\PageBuilderBundle\Model\BlockContext;
use LiveUX\PageBuilderBundle\Model\BlockInstance;
use LiveUX\PageBuilderBundle\Model\PageKey;
use LiveUX\PageBuilderBundle\Registry\BlockRegistry;
use LiveUX\PageBuilderBundle\Service\PageBuilderCacheInvalidator;
use LiveUX\PageBuilderBundle\Service\UiTranslator;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\Service\ResetInterface;
use Twig\Environment;
use WeakMap;

/**
 * Renders a list of BlockInstance items with cache-aware batch preloading (N+1 protection),
 * optional fragment caching for CacheableBlockInterface, live Profiler telemetry,
 * schema upgrading, device/schedule visibility rules, and graceful unknown-block degradation.
 */
final class PageRenderer implements ResetInterface
{
    /** @var ?list<BlockMetadata> */
    private ?array $cachedSlotAllowedBlocks = null;

    /** @var list<array{page: string, blockId: string, blockType: string, durationMs: float, cacheHit: bool, isEditor: bool}> */
    private array $renderMetrics = [];

    /** @var WeakMap<BlockInstance, array<string, string>> */
    private WeakMap $cacheKeyMemo;

    /** @var WeakMap<BlockInstance, BlockInstance> */
    private WeakMap $upgradeMemo;

    private ?bool $hasSlotWrapperTemplate = null;

    /**
     * @param iterable<VisibilityRuleInterface> $visibilityRules
     */
    public function __construct(
        private readonly BlockRegistry $blockRegistry,
        private readonly TemplateResolverInterface $templateResolver,
        private readonly Environment $twig,
        private readonly iterable $visibilityRules = [],
        private readonly ?LoggerInterface $logger = null,
        private readonly int $maxSlotDepth = 2,
        private readonly ?CacheInterface $cache = null,
        private readonly ?UiTranslator $ui = null,
    ) {
        $this->cacheKeyMemo = new WeakMap();
        $this->upgradeMemo = new WeakMap();
    }

    /**
     * @return list<array{page: string, blockId: string, blockType: string, durationMs: float, cacheHit: bool, isEditor: bool}>
     */
    public function getRenderMetrics(): array
    {
        return $this->renderMetrics;
    }

    public function reset(): void
    {
        $this->renderMetrics = [];
        $this->cacheKeyMemo = new WeakMap();
        $this->upgradeMemo = new WeakMap();
        $this->hasSlotWrapperTemplate = null;
    }

    /**
     * @param list<BlockInstance>                  $blocks
     * @param array<string, mixed>                 $requestContext
     * @param ?array<string, array<string, mixed>> $preloadedByType
     * @param array<string, string>                $warmFragments
     */
    public function renderBlocks(
        PageKey $pageKey,
        array $blocks,
        bool $isEditor = false,
        bool $isPreview = false,
        array $requestContext = [],
        int $depth = 0,
        ?array $preloadedByType = null,
        array $warmFragments = [],
    ): string {
        $activeBlocks = [];
        foreach (array_values($blocks) as $index => $block) {
            if (!$isEditor && !$block->active) {
                continue;
            }
            $activeBlocks[] = ['index' => $index, 'block' => $block];
        }

        if ($activeBlocks === []) {
            return '';
        }

        if ($preloadedByType === null) {
            $preloadedByType = $this->preloadForActiveBlocks($pageKey, $activeBlocks, $depth, $isEditor, $isPreview, $requestContext, $warmFragments);
        }
        $html = '';
        $firstVisualEmitted = false;

        foreach ($activeBlocks as $entry) {
            $block = $entry['block'];
            $candidateFirst = $depth === 0 && !$firstVisualEmitted && $block->type !== 'core.announcement';
            $rendered = $this->renderSingleBlock(
                pageKey: $pageKey,
                block: $block,
                position: $entry['index'],
                depth: $depth,
                isEditor: $isEditor,
                isPreview: $isPreview,
                preloadedData: $preloadedByType[$block->type] ?? [],
                requestContext: $requestContext,
                preloadedByType: $preloadedByType,
                isFirst: $depth === 0 ? $candidateFirst : false,
                warmFragments: $warmFragments,
            );
            if ($candidateFirst && $rendered !== '') {
                $firstVisualEmitted = true;
            }
            $html .= $rendered;
        }

        return $html;
    }

    /**
     * Batch-preloads data for all BatchableBlockInterface instances (including nested slots).
     *
     * @param list<BlockInstance> $blocks
     *
     * @return array<string, array<string, mixed>>
     */
    public function preloadForBlocks(PageKey $pageKey, array $blocks): array
    {
        /** @var array<string, list<BlockInstance>> $grouped */
        $grouped = [];
        $this->collectBlocksForPreload($blocks, $grouped, 0);

        $preloaded = [];
        foreach ($grouped as $type => $instances) {
            if (!$this->blockRegistry->has($type)) {
                continue;
            }
            $handler = $this->blockRegistry->get($type);
            if ($handler instanceof BatchableBlockInterface) {
                $preloaded[$type] = $handler->preload($instances, $pageKey);
            }
        }

        return $preloaded;
    }

    /**
     * @param array<string, mixed>                 $preloadedData
     * @param array<string, mixed>                 $requestContext
     * @param ?array<string, array<string, mixed>> $preloadedByType
     * @param array<string, string>                $warmFragments
     */
    public function renderSingleBlock(
        PageKey $pageKey,
        BlockInstance $block,
        int $position = 0,
        int $depth = 0,
        bool $isEditor = false,
        bool $isPreview = false,
        array $preloadedData = [],
        array $requestContext = [],
        ?array $preloadedByType = null,
        ?bool $isFirst = null,
        array $warmFragments = [],
    ): string {
        $startedAt = hrtime(true);

        if (!$this->blockRegistry->has($block->type)) {
            $this->logger?->warning('PageBuilder skipped unknown block type.', [
                'page' => $pageKey->toString(),
                'block_id' => $block->id,
                'block_type' => $block->type,
            ]);

            if (!$isEditor) {
                return '';
            }

            return $this->twig->render('@LiveUXPageBuilder/blocks/default/unknown_editor.html.twig', [
                'block' => $block,
            ]);
        }

        $hideDesktop = !$isEditor && (($block->visibility['desktop'] ?? true) === false);
        $hideMobile = !$isEditor && (($block->visibility['mobile'] ?? true) === false);
        if ($hideDesktop && $hideMobile) {
            return '';
        }

        $handler = $this->blockRegistry->get($block->type);
        $meta = $this->blockRegistry->getMetadata($block->type);
        $effectiveBlock = $this->upgradeIfNeeded($block, $handler, $meta);

        $context = new BlockContext(
            block: $effectiveBlock,
            pageKey: $pageKey,
            isEditor: $isEditor,
            isPreview: $isPreview,
            position: $position,
            depth: $depth,
            preloadedData: $preloadedData,
            requestContext: $requestContext,
        );

        foreach ($this->visibilityRules as $rule) {
            if (!$rule->isVisible($context)) {
                return '';
            }
        }

        $resolvedIsFirst = $isFirst ?? ($position === 0 && $depth === 0);

        $renderFn = function () use ($handler, $meta, $effectiveBlock, $context, $pageKey, $position, $depth, $isEditor, $isPreview, $requestContext, $preloadedByType, $resolvedIsFirst, $warmFragments): string {
            $resolvedData = $handler->resolve($context);
            if (!$isEditor && !$handler->shouldRender($context, $resolvedData)) {
                return '';
            }

            $renderedSlots = [];
            if ($depth < $this->maxSlotDepth) {
                $definedSlots = $handler instanceof SlotContainerInterface
                    ? array_keys($handler->getSlotDefinitions($effectiveBlock))
                    : null;
                $activeSlots = (!$isEditor && isset($resolvedData['_active_slots']) && is_array($resolvedData['_active_slots']))
                    ? $resolvedData['_active_slots']
                    : null;
                foreach ($effectiveBlock->slots as $slotName => $slotChildren) {
                    if ($definedSlots !== null && !in_array($slotName, $definedSlots, true)) {
                        continue;
                    }
                    if ($activeSlots !== null && !in_array($slotName, $activeSlots, true)) {
                        continue;
                    }
                    $renderedSlots[$slotName] = $this->renderBlocks(
                        pageKey: $pageKey,
                        blocks: $slotChildren,
                        isEditor: $isEditor,
                        isPreview: $isPreview,
                        requestContext: $requestContext,
                        depth: $depth + 1,
                        preloadedByType: $preloadedByType,
                        warmFragments: $warmFragments,
                    );
                }
            }

            $template = $handler->getTemplate($context) ?? $this->templateResolver->resolveBlockTemplate($effectiveBlock->type, $context);
            $slotDefinitions = $handler instanceof SlotContainerInterface ? $handler->getSlotDefinitions($effectiveBlock) : [];

            $html = $this->twig->render($template, [
                'block' => $effectiveBlock,
                'data' => $resolvedData,
                'slots' => $renderedSlots,
                'slot_definitions' => $slotDefinitions,
                'slot_allowed_blocks' => $isEditor ? $this->getSlotAllowedBlocks() : [],
                'context' => $context,
                'is_editor' => $isEditor,
                'is_preview' => $isPreview,
                'is_first' => $resolvedIsFirst,
            ]);

            if ($isEditor && $depth > 0 && $this->hasSlotWrapper()) {
                $defaultLabel = $meta?->label ?? $effectiveBlock->type;

                return $this->twig->render('@LiveUXPageBuilder/components/_slot_child_wrapper.html.twig', [
                    'block' => $effectiveBlock,
                    'label' => $this->ui !== null ? $this->ui->blockLabel($effectiveBlock->type, $defaultLabel) : $defaultLabel,
                    'is_selected' => ($requestContext['_editor_selected_id'] ?? null) === $effectiveBlock->id,
                    'html' => $html,
                ]);
            }

            return $html;
        };

        $cacheHit = false;
        $html = $this->renderWithOptionalCache($handler, $context, $effectiveBlock, $isEditor, $isPreview, $renderFn, $cacheHit, $resolvedIsFirst, $warmFragments);

        $this->renderMetrics[] = [
            'page' => $pageKey->toString(),
            'blockId' => $effectiveBlock->id,
            'blockType' => $effectiveBlock->type,
            'durationMs' => round((hrtime(true) - $startedAt) / 1_000_000, 2),
            'cacheHit' => $cacheHit,
            'isEditor' => $isEditor,
        ];

        if ($html === '') {
            return '';
        }

        if ($hideDesktop) {
            return '<div class="pb-hide-desktop">' . $html . '</div>';
        }

        if ($hideMobile) {
            return '<div class="pb-hide-mobile">' . $html . '</div>';
        }

        return $html;
    }

    /**
     * @param callable(): string    $renderFn
     * @param array<string, string> $warmFragments
     */
    private function renderWithOptionalCache(
        object $handler,
        BlockContext $context,
        BlockInstance $block,
        bool $isEditor,
        bool $isPreview,
        callable $renderFn,
        bool &$cacheHit,
        bool $isFirst = false,
        array $warmFragments = [],
    ): string {
        if (
            $isEditor
            || $isPreview
            || $this->cache === null
            || !$handler instanceof CacheableBlockInterface
            || !$handler->isCacheable($context)
            || $this->containsUncacheableSubtree($block)
        ) {
            return $renderFn();
        }

        $cacheKey = $this->buildBlockCacheKey($context->pageKey, $block, $context->position, $context->depth, $this->resolveVaryKey($handler, $context), $isFirst);
        if (array_key_exists($cacheKey, $warmFragments)) {
            $cacheHit = true;

            return $warmFragments[$cacheKey];
        }

        $computed = false;

        $html = $this->cache->get($cacheKey, static function (ItemInterface $item) use ($handler, $context, $renderFn, &$computed): string {
            $computed = true;
            $ttl = $handler->getCacheTtl($context);
            if ($ttl !== null) {
                $item->expiresAfter($ttl);
            }
            $rawTags = array_merge([PageBuilderCacheInvalidator::TAG_ALL_BLOCKS], $handler->getCacheTags($context));
            $tags = [];
            foreach ($rawTags as $rawTag) {
                if (is_string($rawTag) && $rawTag !== '') {
                    $cleanTag = substr((string) preg_replace('/[^A-Za-z0-9_.-]+/', '_', $rawTag), 0, 128);
                    if ($cleanTag !== '') {
                        $tags[$cleanTag] = $cleanTag;
                    }
                }
            }
            if ($tags !== [] && method_exists($item, 'tag')) {
                try {
                    $item->tag(array_values($tags));
                } catch (\Throwable) {
                    // Cache pool does not support tagging; continue without tags.
                }
            }

            return $renderFn();
        });

        $cacheHit = !$computed;

        return $html;
    }

    /**
     * Skips batch preloading for both top-level and nested slot blocks that already have a warm fragment cache entry
     * or are hidden by visibility / inactive A/B variant rules.
     *
     * @param list<array{index: int, block: BlockInstance}> $activeBlocks
     * @param array<string, mixed>                          $requestContext
     * @param array<string, string>                         $warmFragments
     *
     * @return array<string, array<string, mixed>>
     */
    private function preloadForActiveBlocks(
        PageKey $pageKey,
        array $activeBlocks,
        int $depth,
        bool $isEditor,
        bool $isPreview,
        array $requestContext = [],
        array &$warmFragments = [],
    ): array {
        /** @var array<string, list<BlockInstance>> $grouped */
        $grouped = [];
        $canCheckPool = !$isEditor && !$isPreview && $this->cache instanceof CacheItemPoolInterface;
        $this->collectUncachedBlocksForPreload($pageKey, $activeBlocks, $depth, $isEditor, $isPreview, $requestContext, $canCheckPool, $grouped, $warmFragments);

        $preloaded = [];
        foreach ($grouped as $type => $instances) {
            if (!$this->blockRegistry->has($type)) {
                continue;
            }
            $handler = $this->blockRegistry->get($type);
            if ($handler instanceof BatchableBlockInterface) {
                $preloaded[$type] = $handler->preload($instances, $pageKey);
            }
        }

        return $preloaded;
    }

    /**
     * @param list<array{index: int, block: BlockInstance}> $entries
     * @param array<string, mixed>                          $requestContext
     * @param array<string, list<BlockInstance>>            $grouped
     * @param array<string, string>                         $warmFragments
     */
    private function collectUncachedBlocksForPreload(
        PageKey $pageKey,
        array $entries,
        int $depth,
        bool $isEditor,
        bool $isPreview,
        array $requestContext,
        bool $canCheckPool,
        array &$grouped,
        array &$warmFragments,
    ): void {
        $firstVisualCandidateSeen = false;
        foreach ($entries as $entry) {
            $block = $entry['block'];
            if (!$isEditor && ($block->visibility['desktop'] ?? true) === false && ($block->visibility['mobile'] ?? true) === false) {
                continue;
            }
            if (!$this->blockRegistry->has($block->type)) {
                continue;
            }

            $handler = $this->blockRegistry->get($block->type);
            $effectiveBlock = $this->upgradeIfNeeded($block, $handler, $this->blockRegistry->getMetadata($block->type));
            $probeContext = new BlockContext(
                block: $effectiveBlock,
                pageKey: $pageKey,
                isEditor: $isEditor,
                isPreview: $isPreview,
                position: $entry['index'],
                depth: $depth,
                requestContext: $requestContext,
            );
            foreach ($this->visibilityRules as $rule) {
                if (!$rule->isVisible($probeContext)) {
                    continue 2;
                }
            }

            $candidateFirst = $depth === 0 && !$firstVisualCandidateSeen && $effectiveBlock->type !== 'core.announcement';
            $warmHitHtml = null;
            if ($canCheckPool && $this->tryReadWarmFragmentCache($handler, $probeContext, $effectiveBlock, $entry['index'], $depth, $candidateFirst, $warmFragments, $warmHitHtml)) {
                if ($candidateFirst && $warmHitHtml !== '') {
                    $firstVisualCandidateSeen = true;
                }
                continue;
            }
            if ($candidateFirst) {
                $firstVisualCandidateSeen = true;
            }

            $grouped[$effectiveBlock->type][] = $effectiveBlock;
            if ($depth >= $this->maxSlotDepth) {
                continue;
            }

            $definedSlots = $handler instanceof SlotContainerInterface
                ? array_keys($handler->getSlotDefinitions($effectiveBlock))
                : null;
            $activeSlots = null;
            if (!$isEditor && $effectiveBlock->type === 'core.ab_test') {
                $resolved = $handler->resolve($probeContext);
                if (isset($resolved['_active_slots']) && is_array($resolved['_active_slots'])) {
                    $activeSlots = $resolved['_active_slots'];
                }
            }

            foreach ($effectiveBlock->slots as $slotName => $children) {
                if ($definedSlots !== null && !in_array($slotName, $definedSlots, true)) {
                    continue;
                }
                if ($activeSlots !== null && !in_array($slotName, $activeSlots, true)) {
                    continue;
                }
                $childEntries = [];
                foreach (array_values($children) as $childIdx => $child) {
                    if ($isEditor || $child->active) {
                        $childEntries[] = ['index' => $childIdx, 'block' => $child];
                    }
                }
                if ($childEntries !== []) {
                    $this->collectUncachedBlocksForPreload($pageKey, $childEntries, $depth + 1, $isEditor, $isPreview, $requestContext, $canCheckPool, $grouped, $warmFragments);
                }
            }
        }
    }

    /**
     * @param array<string, string> $warmFragments
     */
    private function tryReadWarmFragmentCache(
        object $handler,
        BlockContext $probeContext,
        BlockInstance $effectiveBlock,
        int $position,
        int $depth,
        bool $isFirst,
        array &$warmFragments,
        ?string &$hitHtml = null,
    ): bool {
        $hitHtml = null;
        if (!$this->cache instanceof CacheItemPoolInterface || !$handler instanceof CacheableBlockInterface || $this->containsUncacheableSubtree($effectiveBlock)) {
            return false;
        }

        if (!$handler->isCacheable($probeContext)) {
            return false;
        }

        $cacheKey = $this->buildBlockCacheKey($probeContext->pageKey, $effectiveBlock, $position, $depth, $this->resolveVaryKey($handler, $probeContext), $isFirst);
        $item = $this->cache->getItem($cacheKey);
        if (!$item->isHit()) {
            return false;
        }

        $value = $item->get();
        if (!is_string($value)) {
            $this->cache->deleteItem($cacheKey);

            return false;
        }

        $warmFragments[$cacheKey] = $value;
        $hitHtml = $value;

        return true;
    }

    private function upgradeIfNeeded(BlockInstance $block, object $handler, ?BlockMetadata $meta): BlockInstance
    {
        if (!$handler instanceof BlockUpgraderInterface || $meta === null || $block->schemaVersion >= $meta->schemaVersion) {
            return $block;
        }

        if (isset($this->upgradeMemo[$block])) {
            return $this->upgradeMemo[$block];
        }

        $upgraded = new BlockInstance(
            id: $block->id,
            type: $block->type,
            schemaVersion: $meta->schemaVersion,
            active: $block->active,
            data: $handler->upgrade($block->data, $block->schemaVersion),
            slots: $block->slots,
            style: $block->style,
            visibility: $block->visibility,
            schedule: $block->schedule,
            locked: $block->locked,
            globalRef: $block->globalRef,
            note: $block->note,
        );
        $this->upgradeMemo[$block] = $upgraded;

        return $upgraded;
    }

    private function containsUncacheableSubtree(BlockInstance $block, int $depth = 0): bool
    {
        if (in_array($block->type, ['core.form', 'core.ab_test', 'core.countdown', 'core.faq', 'core.navigation'], true)) {
            return true;
        }
        $role = is_string($block->visibility['role'] ?? null) ? trim($block->visibility['role']) : '';
        $utm = is_string($block->visibility['utm'] ?? null) ? trim($block->visibility['utm']) : '';
        if (($role !== '' && strtolower($role) !== 'all') || $utm !== '') {
            return true;
        }
        if ($depth > 0) {
            if ($this->blockRegistry->has($block->type)) {
                $childHandler = $this->blockRegistry->get($block->type);
                if (!$childHandler instanceof CacheableBlockInterface || $childHandler instanceof CacheVaryingBlockInterface) {
                    return true;
                }
            }
            $startAt = $block->schedule['startAt'] ?? null;
            $endAt = $block->schedule['endAt'] ?? null;
            if ((is_string($startAt) && trim($startAt) !== '') || (is_string($endAt) && trim($endAt) !== '')) {
                return true;
            }
        }
        if ($depth >= $this->maxSlotDepth) {
            return false;
        }
        foreach ($block->slots as $children) {
            foreach ($children as $child) {
                if ($this->containsUncacheableSubtree($child, $depth + 1)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function buildBlockCacheKey(PageKey $pageKey, BlockInstance $block, int $position, int $depth, string $varyKey = '', bool $isFirst = false): string
    {
        $memoId = $pageKey->toString() . '|' . $block->id . '|' . $position . '|' . $depth . '|' . $varyKey . '|' . ($isFirst ? '1' : '0');
        $bucket = $this->cacheKeyMemo[$block] ?? [];
        if (isset($bucket[$memoId])) {
            return $bucket[$memoId];
        }

        $fingerprint = hash('sha256', json_encode([
            'page' => $pageKey->toString(),
            'block' => $block->toArray(),
            'pos' => $position,
            'depth' => $depth,
            'vary' => $varyKey,
            'first' => $isFirst,
        ], JSON_THROW_ON_ERROR));

        $key = 'liveux_pb_blk_' . $fingerprint;
        $bucket[$memoId] = $key;
        $this->cacheKeyMemo[$block] = $bucket;

        return $key;
    }

    private function resolveVaryKey(object $handler, BlockContext $context): string
    {
        return $handler instanceof CacheVaryingBlockInterface ? mb_substr($handler->getCacheVaryKey($context), 0, 120) : '';
    }

    private function hasSlotWrapper(): bool
    {
        if ($this->hasSlotWrapperTemplate === null) {
            $this->hasSlotWrapperTemplate = $this->twig->getLoader()->exists('@LiveUXPageBuilder/components/_slot_child_wrapper.html.twig');
        }

        return $this->hasSlotWrapperTemplate;
    }

    /**
     * @return list<BlockMetadata>
     */
    private function getSlotAllowedBlocks(): array
    {
        if ($this->cachedSlotAllowedBlocks !== null) {
            return $this->cachedSlotAllowedBlocks;
        }

        $this->cachedSlotAllowedBlocks = array_values(array_filter(
            $this->blockRegistry->allMetadata(),
            static fn (BlockMetadata $meta): bool => $meta->allowInSlots,
        ));

        return $this->cachedSlotAllowedBlocks;
    }

    /**
     * @param list<BlockInstance>                $blocks
     * @param array<string, list<BlockInstance>> $grouped
     */
    private function collectBlocksForPreload(array $blocks, array &$grouped, int $depth): void
    {
        foreach ($blocks as $block) {
            $grouped[$block->type][] = $block;
            if ($depth < $this->maxSlotDepth) {
                foreach ($block->slots as $children) {
                    $this->collectBlocksForPreload($children, $grouped, $depth + 1);
                }
            }
        }
    }
}
