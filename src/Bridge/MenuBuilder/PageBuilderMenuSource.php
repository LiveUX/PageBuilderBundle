<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Bridge\MenuBuilder;

use LiveUX\MenuBuilderBundle\Contract\BatchResolvableMenuSourceInterface;
use LiveUX\MenuBuilderBundle\Model\MenuSourceItem;
use LiveUX\MenuBuilderBundle\Model\MenuSourceResult;
use LiveUX\PageBuilderBundle\Contract\PreviewUrlResolverInterface;
use LiveUX\PageBuilderBundle\Model\PageKey;
use LiveUX\PageBuilderBundle\Security\LinkValidator;
use LiveUX\PageBuilderBundle\Service\PageManager;
use LiveUX\PageBuilderBundle\Service\UiTranslator;

/**
 * Exposes published PageBuilder pages as a searchable, batch-resolvable link source
 * inside LiveUX MenuBuilderBundle (auto-registered when both bundles are installed).
 */
final class PageBuilderMenuSource implements BatchResolvableMenuSourceInterface
{
    public const string SOURCE_KEY = 'page_builder_page';

    public function __construct(
        private readonly PageManager $pageManager,
        private readonly PreviewUrlResolverInterface $urlResolver,
        private readonly ?UiTranslator $ui = null,
        private readonly LinkValidator $linkValidator = new LinkValidator(),
    ) {
    }

    public function getKey(): string
    {
        return self::SOURCE_KEY;
    }

    public function getLabel(): string
    {
        return $this->ui !== null
            ? $this->ui->trans('page_builder.nav.source_label', 'PageBuilder Pages')
            : 'PageBuilder Pages';
    }

    public function getBadgeColor(): string
    {
        return 'indigo';
    }

    public function isSearchable(): bool
    {
        return true;
    }

    public function search(string $query = '', int $page = 1, int $limit = 20): MenuSourceResult
    {
        $safePage = max(1, $page);
        $safeLimit = max(1, min(100, $limit));
        $needle = mb_strtolower(trim($query));

        $matched = $this->collectMatchingItems($needle);
        $total = count($matched);
        $offset = ($safePage - 1) * $safeLimit;
        $slice = array_slice($matched, $offset, $safeLimit);

        return new MenuSourceResult(
            items: $slice,
            page: $safePage,
            limit: $safeLimit,
            hasMore: ($offset + $safeLimit) < $total,
            total: $total,
        );
    }

    public function resolveItem(string $entityId): ?MenuSourceItem
    {
        $key = $this->parseExactPageKey($entityId);
        if ($key === null) {
            return null;
        }

        $document = $this->pageManager->load($key);
        if ($document === null || $document->effectivePublishedBlocks() === null) {
            return null;
        }

        return $this->buildSourceItem($key, $document->effectivePublishedMeta());
    }

    public function resolveItems(array $entityIds): array
    {
        $keysByEntityId = [];
        foreach (array_unique($entityIds) as $entityId) {
            $key = $this->parseExactPageKey($entityId);
            if ($key !== null) {
                $keysByEntityId[$entityId] = $key;
            }
        }

        if ($keysByEntityId === []) {
            return [];
        }

        $documents = $this->pageManager->loadMany(array_values($keysByEntityId));
        $resolved = [];
        foreach ($keysByEntityId as $entityId => $key) {
            $document = $documents[$key->toString()] ?? null;
            if ($document === null || $document->effectivePublishedBlocks() === null) {
                continue;
            }
            $item = $this->buildSourceItem($key, $document->effectivePublishedMeta());
            if ($item !== null) {
                $resolved[$entityId] = $item;
            }
        }

        return $resolved;
    }

    private function parseExactPageKey(string $entityId): ?PageKey
    {
        $trimmed = trim($entityId);
        if ($trimmed === '') {
            return null;
        }

        $key = PageKey::fromString($trimmed);
        if ($key->isInternal() || $key->toString() !== $trimmed) {
            return null;
        }

        return $key;
    }

    /**
     * @return list<MenuSourceItem>
     */
    private function collectMatchingItems(string $needle): array
    {
        $items = [];
        foreach ($this->pageManager->loadPublishedSummaries() as $entry) {
            $key = $entry['key'];
            $item = $this->buildSourceItem($key, $entry['meta']);
            if ($item === null) {
                continue;
            }

            if ($needle !== '' && !$this->matchesQuery($item, $key, $needle)) {
                continue;
            }

            $items[] = $item;
        }

        usort(
            $items,
            static fn (MenuSourceItem $a, MenuSourceItem $b): int => strcasecmp($a->label, $b->label)
                ?: strcmp($a->entityId, $b->entityId),
        );

        return $items;
    }

    /**
     * @param array<string, mixed> $meta
     */
    private function buildSourceItem(PageKey $key, array $meta): ?MenuSourceItem
    {
        $rawUrl = $this->urlResolver->resolvePageUrl($key);
        $url = $rawUrl !== null ? $this->linkValidator->sanitize($rawUrl) : '';
        if ($url === '') {
            return null;
        }

        $title = is_string($meta['title'] ?? null)
            ? trim($meta['title'])
            : '';
        $label = $title !== ''
            ? $title
            : ucwords(str_replace(['-', '_'], ' ', $key->code));

        return new MenuSourceItem(
            entityId: $key->toString(),
            label: $label,
            url: $url,
            subtitle: sprintf('%s · %s', $url, $key->locale),
            metadata: [
                'pageKey' => $key->toString(),
                'code' => $key->code,
                'locale' => $key->locale,
                'theme' => $key->theme,
                'channel' => $key->channel,
            ],
        );
    }

    private function matchesQuery(MenuSourceItem $item, PageKey $key, string $needle): bool
    {
        $haystack = mb_strtolower(implode(' ', [
            $item->label,
            $item->url,
            $key->code,
            $key->locale,
            $key->theme,
            $key->channel,
        ]));

        return str_contains($haystack, $needle);
    }
}
