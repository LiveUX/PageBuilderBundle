<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\DataCollector;

use LiveUX\PageBuilderBundle\PageBuilderBundle;
use LiveUX\PageBuilderBundle\Registry\BlockRegistry;
use LiveUX\PageBuilderBundle\Registry\HierarchyProviderRegistry;
use LiveUX\PageBuilderBundle\Renderer\PageRenderer;
use Symfony\Bundle\FrameworkBundle\DataCollector\AbstractDataCollector;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class PageBuilderDataCollector extends AbstractDataCollector
{
    private const int MAX_RENDER_METRICS = 200;

    public function __construct(
        private readonly BlockRegistry $blockRegistry,
        private readonly HierarchyProviderRegistry $hierarchyRegistry,
        private readonly ?PageRenderer $pageRenderer = null,
    ) {
    }

    public function collect(Request $request, Response $response, ?Throwable $exception = null): void
    {
        $metrics = $this->pageRenderer?->getRenderMetrics($request) ?? [];
        $totalMs = 0.0;
        $cacheHits = 0;
        $pages = [];

        foreach ($metrics as $m) {
            $totalMs += $m['durationMs'];
            if ($m['cacheHit']) {
                ++$cacheHits;
            }
            $pages[$m['page']] = true;
        }

        $allBlocks = $this->blockRegistry->allMetadata();
        $this->data = [
            'version' => PageBuilderBundle::VERSION,
            'blocks_count' => count($allBlocks),
            'blocks' => $metrics !== [] ? array_map(static fn ($m): array => $m->toArray(), $allBlocks) : [],
            'hierarchy_providers' => $this->hierarchyRegistry->allMetadata(),
            'render_metrics' => array_slice($metrics, 0, self::MAX_RENDER_METRICS),
            'rendered_count' => count($metrics),
            'rendered_pages' => array_keys($pages),
            'total_render_ms' => round($totalMs, 2),
            'cache_hits' => $cacheHits,
        ];
    }

    public function getName(): string
    {
        return 'liveux_page_builder';
    }

    public static function getTemplate(): ?string
    {
        return '@LiveUXPageBuilder/profiler/page_builder.html.twig';
    }

    public function getVersion(): string
    {
        return (string) ($this->data['version'] ?? PageBuilderBundle::VERSION);
    }

    public function getBlocksCount(): int
    {
        return (int) ($this->data['blocks_count'] ?? 0);
    }

    public function getRenderedCount(): int
    {
        return (int) ($this->data['rendered_count'] ?? 0);
    }

    public function getTotalRenderMs(): float
    {
        return (float) ($this->data['total_render_ms'] ?? 0.0);
    }

    public function getCacheHits(): int
    {
        return (int) ($this->data['cache_hits'] ?? 0);
    }

    /**
     * @return list<string>
     */
    public function getRenderedPages(): array
    {
        return is_array($this->data['rendered_pages'] ?? null) ? $this->data['rendered_pages'] : [];
    }

    /**
     * @return list<array{page: string, blockId: string, blockType: string, durationMs: float, cacheHit: bool, isEditor: bool}>
     */
    public function getRenderMetrics(): array
    {
        return is_array($this->data['render_metrics'] ?? null) ? $this->data['render_metrics'] : [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getBlocks(): array
    {
        return is_array($this->data['blocks'] ?? null) ? $this->data['blocks'] : [];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function getHierarchyProviders(): array
    {
        return is_array($this->data['hierarchy_providers'] ?? null) ? $this->data['hierarchy_providers'] : [];
    }

    /**
     * @return array{
     *     label: string,
     *     shortLabel: string,
     *     version: string,
     *     count: int,
     *     badge: ?string,
     *     status: string,
     *     metrics: list<array{label: string, value: string}>,
     * }
     */
    public function getLiveuxProfilerSummary(): array
    {
        $renderedCount = $this->getRenderedCount();
        $totalRenderMs = $this->getTotalRenderMs();
        $cacheHits = $this->getCacheHits();
        $blocksCount = $this->getBlocksCount();

        return [
            'label' => 'PageBuilder',
            'shortLabel' => 'PB',
            'version' => $this->getVersion(),
            'count' => $renderedCount,
            'badge' => $renderedCount > 0 ? (string) $renderedCount : null,
            'status' => 'normal',
            'metrics' => [
                ['label' => 'Rendered Blocks', 'value' => sprintf('%d (%s ms)', $renderedCount, $totalRenderMs)],
                ['label' => 'Cache Hits', 'value' => sprintf('%d / %d', $cacheHits, $renderedCount)],
                ['label' => 'Registered Blocks', 'value' => (string) $blocksCount],
            ],
        ];
    }
}
