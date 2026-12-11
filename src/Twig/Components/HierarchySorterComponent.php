<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Twig\Components;

use LiveUX\PageBuilderBundle\Contract\BulkHierarchyProviderInterface;
use LiveUX\PageBuilderBundle\Contract\ImageUrlResolverInterface;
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

    public ?string $flashMessage = null;

    public function __construct(
        private readonly HierarchyProviderRegistry $registry,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly ?AuthorizationCheckerInterface $authChecker = null,
        private readonly ?ImageUrlResolverInterface $imageUrlResolver = null,
    ) {
    }

    #[PreReRender]
    public function guardReRender(): void
    {
        $this->denyUnlessViewable();
        if (mb_strlen($this->search) > 100) {
            $this->search = mb_substr($this->search, 0, 100);
        }
        if ($this->parentId !== null && mb_strlen($this->parentId) > 128) {
            $this->parentId = mb_substr($this->parentId, 0, 128);
        }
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
        $cleanId = mb_substr(trim($nodeId), 0, 128);
        $this->parentId = $cleanId !== '' ? $cleanId : null;
        $this->search = '';
    }

    #[LiveAction]
    public function goToParent(#[LiveArg] ?string $parentId = null): void
    {
        $this->denyUnlessViewable();
        $cleanId = $parentId !== null ? mb_substr(trim($parentId), 0, 128) : '';
        $this->parentId = $cleanId !== '' ? $cleanId : null;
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

        $cleanIds = array_slice(
            array_values(array_filter(array_map(static fn (mixed $v): string => is_scalar($v) ? (string) $v : '', $orderedIds), static fn (string $v): bool => $v !== '')),
            0,
            500,
        );
        if ($cleanIds === []) {
            return;
        }

        $this->registry->get($this->provider)->reorder($this->parentId, $cleanIds);
        $this->eventDispatcher->dispatch(new HierarchyChangedEvent($this->provider, 'reorder', $this->parentId, $cleanIds));
        $this->flashMessage = 'Order saved.';
    }

    #[LiveAction]
    public function toggleVisibility(#[LiveArg] string $nodeId, #[LiveArg] bool $visible): void
    {
        $this->denyUnlessEditable();
        if (!$this->registry->has($this->provider)) {
            return;
        }

        $this->registry->get($this->provider)->toggleVisibility($nodeId, $visible);
        $this->eventDispatcher->dispatch(new HierarchyChangedEvent($this->provider, 'visibility', $this->parentId, [$nodeId]));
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

        $affected = array_slice(
            array_values(array_unique(array_filter(
                array_map(static fn (mixed $id): string => is_scalar($id) ? trim((string) $id) : '', $nodeIds),
                static fn (string $id): bool => $id !== '',
            ))),
            0,
            500,
        );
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

        $meta = $this->getProviderMeta();
        if ($meta === null || !$meta['supportsCoverEdit']) {
            return;
        }

        $cleanPath = $this->sanitizeCoverImagePath($imagePath);
        $this->registry->get($this->provider)->updateCoverImage($nodeId, $cleanPath);
        $this->eventDispatcher->dispatch(new HierarchyChangedEvent($this->provider, 'cover_image', $this->parentId, [$nodeId]));
        $this->flashMessage = 'Cover image updated.';
    }

    #[LiveAction]
    public function moveNode(#[LiveArg] string $nodeId, #[LiveArg] ?string $newParentId = null, #[LiveArg] int $position = 0): void
    {
        $this->denyUnlessEditable();
        if (!$this->registry->has($this->provider)) {
            return;
        }

        $cleanId = trim($nodeId);
        if ($cleanId === '') {
            return;
        }

        $meta = $this->getProviderMeta();
        if ($meta === null || !$meta['supportsReparenting']) {
            return;
        }
        $targetParent = ($newParentId !== null && trim($newParentId) !== '') ? trim($newParentId) : null;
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

    private function sanitizeCoverImagePath(?string $imagePath): ?string
    {
        if ($imagePath === null) {
            return null;
        }

        $trimmed = trim($imagePath);
        if ($trimmed === '' || preg_match('/[\x00-\x1F\x7F]/', $trimmed) === 1) {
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
            if (preg_match('/\s/', $trimmed) === 1 || !in_array(strtolower($scheme), ['http', 'https'], true) || !is_string($host) || $host === '') {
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
