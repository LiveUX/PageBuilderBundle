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
use LiveUX\PageBuilderBundle\Preview\PreviewContext;
use LiveUX\PageBuilderBundle\Registry\BlockRegistry;
use LiveUX\PageBuilderBundle\Service\PageBuilderCacheInvalidator;
use LiveUX\PageBuilderBundle\Service\UiTranslator;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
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
    private const int MAX_RENDER_METRICS = 1000;

    /** @var ?list<BlockMetadata> */
    private ?array $cachedSlotAllowedBlocks = null;

    /** @var list<array{page: string, blockId: string, blockType: string, durationMs: float, cacheHit: bool, isEditor: bool}> */
    private array $renderMetrics = [];

    /** @var WeakMap<Request, list<array{page: string, blockId: string, blockType: string, durationMs: float, cacheHit: bool, isEditor: bool}>> */
    private WeakMap $requestRenderMetrics;

    /** @var WeakMap<BlockInstance, array<string, string>> */
    private WeakMap $cacheKeyMemo;

    /** @var WeakMap<BlockInstance, BlockInstance> */
    private WeakMap $upgradeMemo;

    private ?bool $hasSlotWrapperTemplate = null;

    private ?bool $hasCustomVisibilityRules = null;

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
        private readonly ?RequestStack $requestStack = null,
    ) {
        $this->requestRenderMetrics = new WeakMap();
        $this->cacheKeyMemo = new WeakMap();
        $this->upgradeMemo = new WeakMap();
    }

    /**
     * @return list<array{page: string, blockId: string, blockType: string, durationMs: float, cacheHit: bool, isEditor: bool}>
     */
    public function getRenderMetrics(?Request $request = null): array
    {
        if ($this->requestStack === null) {
            return $this->renderMetrics;
        }

        if ($request !== null) {
            return $this->requestRenderMetrics[$request] ?? [];
        }

        $current = $this->requestStack->getCurrentRequest();
        if ($current !== null) {
            return $this->requestRenderMetrics[$current] ?? [];
        }

        return $this->renderMetrics;
    }

    public function reset(): void
    {
        $this->renderMetrics = [];
        $this->requestRenderMetrics = new WeakMap();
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
        array $preloadedBlockIds = [],
    ): string {
        if ($isPreview) {
            $this->markPreviewRequest();
        }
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
            $preloadedByType = $this->preloadForActiveBlocks($pageKey, $activeBlocks, $depth, $isEditor, $isPreview, $requestContext, $warmFragments, $preloadedBlockIds);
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
                preloadedBlockIds: $preloadedBlockIds,
            );
            if ($candidateFirst && trim($rendered) !== '') {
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
        array $preloadedBlockIds = [],
    ): string {
        $startedAt = hrtime(true);
        if ($isPreview) {
            $this->markPreviewRequest();
        }

        if (!$isEditor && !$block->active) {
            return '';
        }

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

        $renderFn = function () use ($handler, $meta, $effectiveBlock, $context, $pageKey, $position, $depth, $isEditor, $isPreview, $requestContext, $preloadedByType, $resolvedIsFirst, $warmFragments, $preloadedBlockIds): string {
            $activeContext = $context;
            $needsFallbackPreload = $handler instanceof BatchableBlockInterface
                && !isset($preloadedBlockIds[$effectiveBlock->id])
                && (
                    $preloadedBlockIds !== []
                    || ($context->preloadedData === [] && ($preloadedByType === null || !array_key_exists($effectiveBlock->type, $preloadedByType)))
                );
            if ($needsFallbackPreload) {
                $activeContext = new BlockContext(
                    block: $effectiveBlock,
                    pageKey: $pageKey,
                    isEditor: $isEditor,
                    isPreview: $isPreview,
                    position: $position,
                    depth: $depth,
                    preloadedData: $handler->preload([$effectiveBlock], $pageKey),
                    requestContext: $requestContext,
                );
            }

            $resolvedData = $handler->resolve($activeContext);
            if (!$isEditor && !$handler->shouldRender($activeContext, $resolvedData)) {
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
                $childRequestContext = $requestContext;
                $ownUtm = is_string($effectiveBlock->visibility['utm'] ?? null) ? trim($effectiveBlock->visibility['utm']) : '';
                if ($ownUtm !== '') {
                    $ancestorUtms = is_array($childRequestContext['_pb_ancestor_utms'] ?? null)
                        ? $childRequestContext['_pb_ancestor_utms']
                        : [];
                    $ancestorUtms[] = $ownUtm;
                    $childRequestContext['_pb_ancestor_utms'] = $ancestorUtms;
                }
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
                        requestContext: $childRequestContext,
                        depth: $depth + 1,
                        preloadedByType: $preloadedByType,
                        warmFragments: $warmFragments,
                        preloadedBlockIds: $preloadedBlockIds,
                    );
                }
            }

            $template = $handler->getTemplate($activeContext) ?? $this->templateResolver->resolveBlockTemplate($effectiveBlock->type, $activeContext);
            $slotDefinitions = $handler instanceof SlotContainerInterface ? $handler->getSlotDefinitions($effectiveBlock) : [];

            $html = $this->twig->render($template, [
                'block' => $effectiveBlock,
                'data' => $resolvedData,
                'slots' => $renderedSlots,
                'slot_definitions' => $slotDefinitions,
                'slot_allowed_blocks' => $isEditor ? $this->getSlotAllowedBlocks() : [],
                'context' => $activeContext,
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

        $this->recordRenderMetric([
            'page' => $pageKey->toString(),
            'blockId' => $effectiveBlock->id,
            'blockType' => $effectiveBlock->type,
            'durationMs' => round((hrtime(true) - $startedAt) / 1_000_000, 2),
            'cacheHit' => $cacheHit,
            'isEditor' => $isEditor,
        ]);

        if (trim($html) === '') {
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
     * @param array{page: string, blockId: string, blockType: string, durationMs: float, cacheHit: bool, isEditor: bool} $metric
     */
    private function recordRenderMetric(array $metric): void
    {
        $current = $this->requestStack?->getCurrentRequest();
        if ($current !== null) {
            $list = $this->requestRenderMetrics[$current] ?? [];
            if (count($list) < self::MAX_RENDER_METRICS) {
                $list[] = $metric;
                $this->requestRenderMetrics[$current] = $list;
            }

            return;
        }

        if (count($this->renderMetrics) < self::MAX_RENDER_METRICS) {
            $this->renderMetrics[] = $metric;
        }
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
        ) {
            return $renderFn();
        }

        $cacheKey = $this->buildBlockCacheKey($context->pageKey, $block, $context->position, $context->depth, $this->resolveVaryKey($handler, $context), $isFirst);
        if (array_key_exists($cacheKey, $warmFragments)) {
            $cacheHit = true;

            return $warmFragments[$cacheKey];
        }

        $subtreeMeta = $this->collectSubtreeCacheMeta($block, $context);
        if ($subtreeMeta === null) {
            return $renderFn();
        }

        $ttl = $handler->getCacheTtl($context);
        if ($subtreeMeta['ttl'] !== null) {
            $ttl = $ttl === null ? $subtreeMeta['ttl'] : min($ttl, $subtreeMeta['ttl']);
        }
        if ($ttl !== null && $ttl <= 0) {
            return $renderFn();
        }

        $computed = false;

        $html = $this->cache->get($cacheKey, static function (ItemInterface $item) use ($handler, $context, $subtreeMeta, $ttl, $renderFn, &$computed): string {
            $computed = true;
            if ($ttl !== null) {
                $item->expiresAfter($ttl);
            }
            $rawTags = array_merge(
                [PageBuilderCacheInvalidator::TAG_ALL_BLOCKS],
                $handler->getCacheTags($context),
                $subtreeMeta['tags'],
            );
            $tags = [];
            foreach ($rawTags as $rawTag) {
                $cleanTag = PageBuilderCacheInvalidator::normalizeTag($rawTag);
                if ($cleanTag !== null) {
                    $tags[$cleanTag] = $cleanTag;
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
        array &$preloadedBlockIds = [],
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
                foreach ($instances as $instance) {
                    $preloadedBlockIds[$instance->id] = true;
                }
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
        $firstVisualUncertain = false;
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

            $isVisualCandidate = $depth === 0 && $effectiveBlock->type !== 'core.announcement';
            $candidateFirst = $isVisualCandidate && !$firstVisualCandidateSeen && !$firstVisualUncertain;
            $warmHitHtml = null;
            if ($canCheckPool) {
                $warmHit = $this->tryReadWarmFragmentCache($handler, $probeContext, $effectiveBlock, $entry['index'], $depth, $candidateFirst, $warmFragments, $warmHitHtml);
                if (!$warmHit && $isVisualCandidate && !$firstVisualCandidateSeen && $firstVisualUncertain) {
                    $warmHit = $this->tryReadWarmFragmentCache($handler, $probeContext, $effectiveBlock, $entry['index'], $depth, true, $warmFragments, $warmHitHtml);
                }
                if ($warmHit) {
                    if (($candidateFirst || $firstVisualUncertain) && trim((string) $warmHitHtml) !== '') {
                        $firstVisualCandidateSeen = true;
                    }
                    continue;
                }
            }
            if ($candidateFirst) {
                $firstVisualUncertain = true;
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

            $childRequestContext = $requestContext;
            $ownUtm = is_string($effectiveBlock->visibility['utm'] ?? null) ? trim($effectiveBlock->visibility['utm']) : '';
            if ($ownUtm !== '') {
                $ancestorUtms = is_array($childRequestContext['_pb_ancestor_utms'] ?? null)
                    ? $childRequestContext['_pb_ancestor_utms']
                    : [];
                $ancestorUtms[] = $ownUtm;
                $childRequestContext['_pb_ancestor_utms'] = $ancestorUtms;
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
                    $this->collectUncachedBlocksForPreload($pageKey, $childEntries, $depth + 1, $isEditor, $isPreview, $childRequestContext, $canCheckPool, $grouped, $warmFragments);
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
        if (
            !$this->cache instanceof CacheItemPoolInterface
            || !$handler instanceof CacheableBlockInterface
            || !$handler->isCacheable($probeContext)
        ) {
            return false;
        }
        $subtreeMeta = $this->collectSubtreeCacheMeta($effectiveBlock, $probeContext);
        if ($subtreeMeta === null) {
            return false;
        }
        $ownTtl = $handler->getCacheTtl($probeContext);
        $effectiveTtl = $ownTtl;
        if ($subtreeMeta['ttl'] !== null) {
            $effectiveTtl = $effectiveTtl === null ? $subtreeMeta['ttl'] : min($effectiveTtl, $subtreeMeta['ttl']);
        }
        if ($effectiveTtl !== null && $effectiveTtl <= 0) {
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

    /**
     * Evaluates cache safety across a block and its nested slot children, returning aggregated
     * child cache tags and shortest TTL, or null if any block in the subtree cannot be safely cached.
     *
     * @return array{ttl: ?int, tags: list<string>}|null
     */
    private function collectSubtreeCacheMeta(BlockInstance $block, BlockContext $context, int $depth = 0): ?array
    {
        if (in_array($block->type, ['core.form', 'core.ab_test', 'core.countdown', 'core.faq', 'core.navigation'], true)) {
            return null;
        }
        $role = is_string($block->visibility['role'] ?? null) ? trim($block->visibility['role']) : '';
        $utm = is_string($block->visibility['utm'] ?? null) ? trim($block->visibility['utm']) : '';
        if (($role !== '' && strtolower($role) !== 'all') || $utm !== '') {
            return null;
        }

        $ttl = null;
        $tags = [];

        if ($depth > 0) {
            if (!$this->blockRegistry->has($block->type)) {
                return null;
            }
            $childHandler = $this->blockRegistry->get($block->type);
            if (!$childHandler instanceof CacheableBlockInterface || $childHandler instanceof CacheVaryingBlockInterface) {
                return null;
            }
            if (!$childHandler->isCacheable($context)) {
                return null;
            }
            $startAt = $block->schedule['startAt'] ?? null;
            $endAt = $block->schedule['endAt'] ?? null;
            if ((is_string($startAt) && trim($startAt) !== '') || (is_string($endAt) && trim($endAt) !== '')) {
                return null;
            }
            $ttl = $childHandler->getCacheTtl($context);
            if ($ttl !== null && $ttl <= 0) {
                return null;
            }
            $tags = $childHandler->getCacheTags($context);
        }

        if ($context->depth >= $this->maxSlotDepth || $block->slots === []) {
            return ['ttl' => $ttl, 'tags' => $tags];
        }

        if (!$this->blockRegistry->has($block->type)) {
            return ['ttl' => $ttl, 'tags' => $tags];
        }

        $containerHandler = $this->blockRegistry->get($block->type);
        $definedSlots = $containerHandler instanceof SlotContainerInterface
            ? array_keys($containerHandler->getSlotDefinitions($block))
            : null;
        if ($definedSlots === []) {
            return ['ttl' => $ttl, 'tags' => $tags];
        }

        if ($this->hasCustomVisibilityRules()) {
            return null;
        }

        foreach ($block->slots as $slotName => $children) {
            if ($definedSlots !== null && !in_array($slotName, $definedSlots, true)) {
                continue;
            }
            foreach (array_values($children) as $childPos => $child) {
                if (!$child->active) {
                    continue;
                }
                if (($child->visibility['desktop'] ?? true) === false && ($child->visibility['mobile'] ?? true) === false) {
                    continue;
                }
                $effectiveChild = $child;
                if ($this->blockRegistry->has($child->type)) {
                    $effectiveChild = $this->upgradeIfNeeded(
                        $child,
                        $this->blockRegistry->get($child->type),
                        $this->blockRegistry->getMetadata($child->type),
                    );
                }
                $childContext = new BlockContext(
                    block: $effectiveChild,
                    pageKey: $context->pageKey,
                    isEditor: false,
                    isPreview: false,
                    position: $childPos,
                    depth: $context->depth + 1,
                    requestContext: $context->requestContext,
                );
                $childMeta = $this->collectSubtreeCacheMeta($effectiveChild, $childContext, $depth + 1);
                if ($childMeta === null) {
                    return null;
                }
                if ($childMeta['ttl'] !== null) {
                    $ttl = $ttl === null ? $childMeta['ttl'] : min($ttl, $childMeta['ttl']);
                }
                if ($childMeta['tags'] !== []) {
                    $tags = array_merge($tags, $childMeta['tags']);
                }
            }
        }

        return ['ttl' => $ttl, 'tags' => $tags];
    }

    private function hasCustomVisibilityRules(): bool
    {
        if ($this->hasCustomVisibilityRules !== null) {
            return $this->hasCustomVisibilityRules;
        }

        foreach ($this->visibilityRules as $rule) {
            if (!$rule instanceof ScheduleVisibilityRule && !$rule instanceof AudienceVisibilityRule) {
                return $this->hasCustomVisibilityRules = true;
            }
        }

        return $this->hasCustomVisibilityRules = false;
    }

    private function buildBlockCacheKey(PageKey $pageKey, BlockInstance $block, int $position, int $depth, string $varyKey = '', bool $isFirst = false): string
    {
        $varyToken = strlen($varyKey) > 64 ? hash('sha256', $varyKey) : $varyKey;
        $memoId = $pageKey->toString() . '|' . $block->id . '|' . $position . '|' . $depth . '|' . $varyToken . '|' . ($isFirst ? '1' : '0');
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
        ], JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));

        $key = 'liveux_pb_blk_' . $fingerprint;
        $bucket[$memoId] = $key;
        $this->cacheKeyMemo[$block] = $bucket;

        return $key;
    }

    private function resolveVaryKey(object $handler, BlockContext $context): string
    {
        return $handler instanceof CacheVaryingBlockInterface ? $handler->getCacheVaryKey($context) : '';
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

    private function markPreviewRequest(): void
    {
        $this->requestStack?->getCurrentRequest()?->attributes->set(PreviewContext::REQUEST_ATTRIBUTE, true);
        $this->requestStack?->getMainRequest()?->attributes->set(PreviewContext::REQUEST_ATTRIBUTE, true);
    }

    /**
     * @param list<BlockInstance>                $blocks
     * @param array<string, list<BlockInstance>> $grouped
     */
    private function collectBlocksForPreload(array $blocks, array &$grouped, int $depth): void
    {
        foreach ($blocks as $block) {
            if (!$block->active) {
                continue;
            }
            $effectiveBlock = $block;
            $definedSlots = null;
            if ($this->blockRegistry->has($block->type)) {
                $handler = $this->blockRegistry->get($block->type);
                $effectiveBlock = $this->upgradeIfNeeded($block, $handler, $this->blockRegistry->getMetadata($block->type));
                $definedSlots = $handler instanceof SlotContainerInterface
                    ? array_keys($handler->getSlotDefinitions($effectiveBlock))
                    : null;
            }
            $grouped[$effectiveBlock->type][] = $effectiveBlock;
            if ($depth < $this->maxSlotDepth) {
                foreach ($effectiveBlock->slots as $slotName => $children) {
                    if ($definedSlots !== null && !in_array($slotName, $definedSlots, true)) {
                        continue;
                    }
                    $this->collectBlocksForPreload($children, $grouped, $depth + 1);
                }
            }
        }
    }
}
