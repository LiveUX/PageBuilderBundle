<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Twig\Components;

use LiveUX\PageBuilderBundle\Contract\BulkHierarchyProviderInterface;
use LiveUX\PageBuilderBundle\Contract\ImageUrlResolverInterface;
use LiveUX\PageBuilderBundle\Contract\MediaPickerInterface;
use LiveUX\PageBuilderBundle\Event\HierarchyChangedEvent;
use LiveUX\PageBuilderBundle\Model\HierarchyBreadcrumb;
use LiveUX\PageBuilderBundle\Model\HierarchyNode;
use LiveUX\PageBuilderBundle\Registry\HierarchyProviderRegistry;
use LiveUX\PageBuilderBundle\Security\PageBuilderPermissions;
use Psr\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\Attribute\PreReRender;
use Symfony\UX\LiveComponent\DefaultActionTrait;

#[AsLiveComponent(
    name: 'LiveUX:PageBuilder:HierarchySorter',
    template: '@LiveUXPageBuilder/components/hierarchy_sorter.html.twig',
)]
final class HierarchySorterComponent
{
    use DefaultActionTrait;

    #[LiveProp]
    public string $provider = '';

    #[LiveProp(writable: true)]
    public ?string $parentId = null;

    #[LiveProp(writable: true)]
    public string $search = '';

    #[LiveProp(writable: true)]
    public bool $onlyVisible = false;

    #[LiveProp]
    public int $stateRevision = 0;

    public ?string $flashMessage = null;

    public function __construct(
        private readonly HierarchyProviderRegistry $registry,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly ?AuthorizationCheckerInterface $authChecker = null,
        private readonly ?ImageUrlResolverInterface $imageUrlResolver = null,
        private readonly ?MediaPickerInterface $mediaPicker = null,
    ) {
    }

    public function getMediaPickerProfile(): string
    {
        if ($this->mediaPicker === null || !$this->mediaPicker->isAvailable()) {
            return '';
        }
        $cfg = $this->mediaPicker->getPickerConfig();

        return is_string($cfg['profile'] ?? null) ? $cfg['profile'] : '';
    }

    #[PreReRender]
    public function guardReRender(): void
    {
        $this->denyUnlessViewable();
        if (mb_strlen($this->search) > 100) {
            $this->search = mb_substr($this->search, 0, 100);
        }
        $this->parentId = $this->normalizeId($this->parentId);
    }

    /**
     * @return list<HierarchyNode>
     */
    public function getNodes(): array
    {
        $this->denyUnlessViewable();
        if (!$this->registry->has($this->provider)) {
            return [];
        }

        $this->parentId = $this->normalizeId($this->parentId);
        $nodes = $this->registry->get($this->provider)->getNodes($this->parentId);
        $query = mb_strtolower(mb_substr(trim($this->search), 0, 100));

        return array_values(array_filter($nodes, function (HierarchyNode $node) use ($query): bool {
            if ($this->onlyVisible && !$node->visible) {
                return false;
            }
            if ($query !== '' && !str_contains(mb_strtolower($node->title), $query)) {
                return false;
            }

            return true;
        }));
    }

    /**
     * @return list<HierarchyBreadcrumb>
     */
    public function getBreadcrumbs(): array
    {
        $this->denyUnlessViewable();
        if (!$this->registry->has($this->provider)) {
            return [];
        }

        $this->parentId = $this->normalizeId($this->parentId);

        return $this->registry->get($this->provider)->getBreadcrumbs($this->parentId);
    }

    /**
     * @return array{alias: string, label: string, supportsReparenting: bool, supportsCoverEdit: bool}|null
     */
    public function getProviderMeta(): ?array
    {
        return $this->registry->getMetadata($this->provider);
    }

    public function getCardTemplate(): ?string
    {
        if (!$this->registry->has($this->provider)) {
            return null;
        }

        return $this->registry->get($this->provider)->getCardTemplate();
    }

    #[LiveAction]
    public function drillInto(#[LiveArg] string $nodeId): void
    {
        $this->denyUnlessViewable();
        $this->parentId = $this->normalizeId($nodeId);
        $this->search = '';
    }

    #[LiveAction]
    public function goToParent(#[LiveArg] ?string $parentId = null): void
    {
        $this->denyUnlessViewable();
        $this->parentId = $this->normalizeId($parentId);
        $this->search = '';
    }

    /**
     * @param list<string> $orderedIds
     */
    #[LiveAction]
    public function reorder(#[LiveArg] array $orderedIds): void
    {
        $this->denyUnlessEditable();
        if (!$this->registry->has($this->provider) || trim($this->search) !== '' || $this->onlyVisible) {
            return;
        }

        $this->parentId = $this->normalizeId($this->parentId);
        $cleanIds = $this->normalizeIdList($orderedIds);
        if ($cleanIds === []) {
            return;
        }

        $provider = $this->registry->get($this->provider);
        $currentNodes = $provider->getNodes($this->parentId);
        if ($currentNodes !== []) {
            $allowed = [];
            foreach ($currentNodes as $node) {
                $nid = $this->normalizeId($node->id);
                if ($nid !== null) {
                    $allowed[$nid] = $nid;
                }
            }
            $scoped = [];
            foreach ($cleanIds as $id) {
                if (isset($allowed[$id]) && !isset($scoped[$id])) {
                    $scoped[$id] = $id;
                }
            }
            if ($scoped === []) {
                return;
            }
            foreach ($allowed as $id) {
                if (!isset($scoped[$id])) {
                    $scoped[$id] = $id;
                }
            }
            $cleanIds = array_values($scoped);
        }

        $provider->reorder($this->parentId, $cleanIds);
        ++$this->stateRevision;
        $this->eventDispatcher->dispatch(new HierarchyChangedEvent($this->provider, 'reorder', $this->parentId, $cleanIds));
        $this->flashMessage = 'Order saved.';
    }

    #[LiveAction]
    public function moveStep(#[LiveArg] string $nodeId, #[LiveArg] int $step): void
    {
        $this->denyUnlessEditable();
        if (!$this->registry->has($this->provider) || trim($this->search) !== '' || $this->onlyVisible) {
            return;
        }

        $cleanId = $this->normalizeId($nodeId);
        $delta = $step < 0 ? -1 : ($step > 0 ? 1 : 0);
        if ($cleanId === null || $delta === 0) {
            return;
        }

        $this->parentId = $this->normalizeId($this->parentId);
        $provider = $this->registry->get($this->provider);
        $ids = [];
        foreach ($provider->getNodes($this->parentId) as $node) {
            $nid = $this->normalizeId($node->id);
            if ($nid !== null) {
                $ids[] = $nid;
            }
        }
        $idx = array_search($cleanId, $ids, true);
        if ($idx === false) {
            return;
        }
        $targetIdx = $idx + $delta;
        if ($targetIdx < 0 || $targetIdx >= count($ids)) {
            return;
        }
        [$ids[$idx], $ids[$targetIdx]] = [$ids[$targetIdx], $ids[$idx]];

        $provider->reorder($this->parentId, $ids);
        ++$this->stateRevision;
        $this->eventDispatcher->dispatch(new HierarchyChangedEvent($this->provider, 'reorder', $this->parentId, $ids));
        $this->flashMessage = 'Order saved.';
    }

    #[LiveAction]
    public function toggleVisibility(#[LiveArg] string $nodeId, #[LiveArg] bool $visible): void
    {
        $this->denyUnlessEditable();
        if (!$this->registry->has($this->provider)) {
            return;
        }

        $cleanId = $this->normalizeId($nodeId);
        if ($cleanId === null) {
            return;
        }

        $this->parentId = $this->normalizeId($this->parentId);
        $this->registry->get($this->provider)->toggleVisibility($cleanId, $visible);
        ++$this->stateRevision;
        $this->eventDispatcher->dispatch(new HierarchyChangedEvent($this->provider, 'visibility', $this->parentId, [$cleanId]));
        $this->flashMessage = $visible ? 'Item is now visible.' : 'Item is now hidden.';
    }

    /**
     * @param list<string> $nodeIds
     */
    #[LiveAction]
    public function bulkToggleVisibility(#[LiveArg] array $nodeIds, #[LiveArg] bool $visible): void
    {
        $this->denyUnlessEditable();
        if (!$this->registry->has($this->provider)) {
            return;
        }

        $this->parentId = $this->normalizeId($this->parentId);
        $affected = $this->normalizeIdList($nodeIds);
        if ($affected === []) {
            return;
        }

        $provider = $this->registry->get($this->provider);
        if ($provider instanceof BulkHierarchyProviderInterface) {
            $provider->bulkToggleVisibility($affected, $visible);
        } else {
            foreach ($affected as $sid) {
                $provider->toggleVisibility($sid, $visible);
            }
        }

        ++$this->stateRevision;
        $this->eventDispatcher->dispatch(new HierarchyChangedEvent($this->provider, 'bulk_visibility', $this->parentId, $affected));
        $this->flashMessage = sprintf('Updated %d item(s).', count($affected));
    }

    #[LiveAction]
    public function updateCoverImage(#[LiveArg] string $nodeId, #[LiveArg] ?string $imagePath = null): void
    {
        $this->denyUnlessEditable();
        if (!$this->registry->has($this->provider)) {
            return;
        }

        $cleanId = $this->normalizeId($nodeId);
        if ($cleanId === null) {
            return;
        }

        $meta = $this->getProviderMeta();
        if ($meta === null || !$meta['supportsCoverEdit']) {
            return;
        }

        $this->parentId = $this->normalizeId($this->parentId);
        $cleanPath = $this->sanitizeCoverImagePath($imagePath);
        $this->registry->get($this->provider)->updateCoverImage($cleanId, $cleanPath);
        $this->eventDispatcher->dispatch(new HierarchyChangedEvent($this->provider, 'cover_image', $this->parentId, [$cleanId]));
        $this->flashMessage = 'Cover image updated.';
    }

    #[LiveAction]
    public function moveNode(#[LiveArg] string $nodeId, #[LiveArg] ?string $newParentId = null, #[LiveArg] int $position = 0): void
    {
        $this->denyUnlessEditable();
        if (!$this->registry->has($this->provider)) {
            return;
        }

        $cleanId = $this->normalizeId($nodeId);
        if ($cleanId === null) {
            return;
        }

        $meta = $this->getProviderMeta();
        if ($meta === null || !$meta['supportsReparenting']) {
            return;
        }
        $targetParent = $this->normalizeId($newParentId);
        if ($targetParent === $cleanId) {
            return;
        }
        $provider = $this->registry->get($this->provider);
        if ($targetParent !== null) {
            foreach ($provider->getBreadcrumbs($targetParent) as $crumb) {
                if ($crumb->id === $cleanId) {
                    return;
                }
            }
        }
        $provider->moveNode($cleanId, $targetParent, max(0, $position));
        $this->eventDispatcher->dispatch(new HierarchyChangedEvent($this->provider, 'move', $targetParent, [$cleanId]));
        $this->flashMessage = 'Item moved.';
    }

    private function normalizeId(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        $clean = mb_substr(trim($raw), 0, 128);

        return $clean !== '' ? $clean : null;
    }

    /**
     * @param array<mixed> $ids
     * @return list<string>
     */
    private function normalizeIdList(array $ids): array
    {
        $clean = [];
        foreach ($ids as $raw) {
            if (!is_string($raw) && !is_int($raw) && !(is_float($raw) && is_finite($raw))) {
                continue;
            }
            $id = $this->normalizeId((string) $raw);
            if ($id !== null) {
                $clean[$id] = $id;
                if (count($clean) >= 500) {
                    break;
                }
            }
        }

        return array_values($clean);
    }

    private function sanitizeCoverImagePath(?string $imagePath): ?string
    {
        if ($imagePath === null) {
            return null;
        }

        $trimmed = trim($imagePath);
        if ($trimmed === '' || strlen($trimmed) > 2048 || preg_match('/[\x00-\x1F\x7F<>"\'`]/', $trimmed) === 1) {
            return null;
        }

        if (str_contains($trimmed, '..') || str_contains($trimmed, '\\') || str_starts_with($trimmed, '//')) {
            return null;
        }

        $parts = parse_url($trimmed);
        if (!is_array($parts)) {
            return null;
        }

        $scheme = $parts['scheme'] ?? null;
        if (is_string($scheme) && $scheme !== '') {
            $host = $parts['host'] ?? null;
            if (
                preg_match('/\s/', $trimmed) === 1
                || isset($parts['user'])
                || isset($parts['pass'])
                || !in_array(strtolower($scheme), ['http', 'https'], true)
                || !is_string($host)
                || !\LiveUX\PageBuilderBundle\Security\LinkValidator::isValidHttpHost($host)
            ) {
                return null;
            }
        } elseif (str_contains($trimmed, ':')) {
            return null;
        }

        if ($this->imageUrlResolver !== null && $this->imageUrlResolver->resolve($trimmed) === null) {
            return null;
        }

        return $trimmed;
    }

    private function denyUnlessViewable(): void
    {
        if (
            $this->authChecker !== null
            && !$this->authChecker->isGranted(PageBuilderPermissions::VIEW)
            && !$this->authChecker->isGranted(PageBuilderPermissions::HIERARCHY_EDIT)
        ) {
            throw new AccessDeniedException('Insufficient permissions to view hierarchy.');
        }
    }

    private function denyUnlessEditable(): void
    {
        if ($this->authChecker !== null && !$this->authChecker->isGranted(PageBuilderPermissions::HIERARCHY_EDIT)) {
            throw new AccessDeniedException('Insufficient permissions to edit hierarchy.');
        }
    }
}
