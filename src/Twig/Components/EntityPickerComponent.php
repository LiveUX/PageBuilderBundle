<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Twig\Components;

use LiveUX\PageBuilderBundle\Registry\EntityPickerRegistry;
use LiveUX\PageBuilderBundle\Security\PageBuilderPermissions;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\Attribute\PreReRender;
use Symfony\UX\LiveComponent\ComponentToolsTrait;
use Symfony\UX\LiveComponent\DefaultActionTrait;

/**
 * Lightweight child component: typing re-renders only this picker (never the whole canvas),
 * then the final selection is emitted up to PageEditorComponent as a single field update.
 */
#[AsLiveComponent(
    name: 'LiveUX:PageBuilder:EntityPicker',
    template: '@LiveUXPageBuilder/components/entity_picker.html.twig',
)]
final class EntityPickerComponent
{
    use ComponentToolsTrait;
    use DefaultActionTrait;

    public const string EVENT_CHANGE = 'pb:picker:change';

    #[LiveProp]
    public string $refType = '';

    #[LiveProp]
    public string $blockId = '';

    #[LiveProp]
    public string $field = '';

    #[LiveProp]
    public string $idPrefix = '';

    #[LiveProp]
    public bool $multiple = false;

    #[LiveProp(updateFromParent: true)]
    public string $value = '';

    #[LiveProp(writable: true)]
    public string $query = '';

    public function __construct(
        private readonly EntityPickerRegistry $registry,
        private readonly ?AuthorizationCheckerInterface $authChecker = null,
    ) {
    }

    #[PreReRender]
    public function guardReRender(): void
    {
        $this->denyUnlessViewable();
        if (mb_strlen($this->query) > EntityPickerRegistry::MAX_QUERY_LENGTH) {
            $this->query = mb_substr($this->query, 0, EntityPickerRegistry::MAX_QUERY_LENGTH);
        }
    }

    /**
     * @return list<string>
     */
    public function getSelectedIds(): array
    {
        return EntityPickerRegistry::sanitizeIds($this->value);
    }

    /**
     * Selected items in stored order; IDs the provider no longer knows are flagged as missing.
     *
     * @return list<array{id: string, label: string, missing: bool}>
     */
    public function getSelectedItems(): array
    {
        $ids = $this->getSelectedIds();
        if ($ids === [] || !$this->isViewable()) {
            return [];
        }

        $labels = $this->registry->getLabels($this->refType, $ids);
        $items = [];
        foreach ($ids as $id) {
            $items[] = ['id' => $id, 'label' => $labels[$id] ?? $id, 'missing' => !isset($labels[$id])];
        }

        return $items;
    }

    /**
     * @return list<array{id: string, label: string, hint: string}>
     */
    public function getResults(): array
    {
        if (trim($this->query) === '' || !$this->isViewable()) {
            return [];
        }

        $selected = array_flip($this->multiple ? $this->getSelectedIds() : []);

        return array_values(array_filter(
            $this->registry->search($this->refType, $this->query, 8),
            static fn (array $row): bool => !isset($selected[$row['id']]),
        ));
    }

    #[LiveAction]
    public function select(#[LiveArg] string $itemId): void
    {
        $this->denyUnless(PageBuilderPermissions::EDIT_DRAFT);
        if ($this->refType !== '' && !$this->registry->has($this->refType)) {
            return;
        }
        $clean = EntityPickerRegistry::sanitizeIds([$itemId]);
        if ($clean === []) {
            return;
        }

        $ids = $this->multiple ? array_values(array_unique([...$this->getSelectedIds(), $clean[0]])) : [$clean[0]];
        $this->commit($ids);
    }

    #[LiveAction]
    public function remove(#[LiveArg] string $itemId): void
    {
        $this->denyUnless(PageBuilderPermissions::EDIT_DRAFT);
        $current = $this->getSelectedIds();
        $remaining = array_values(array_filter($current, static fn (string $id): bool => $id !== $itemId));
        if ($remaining === $current) {
            return;
        }

        $this->commit($remaining);
    }

    /**
     * @param list<string> $ids
     */
    private function commit(array $ids): void
    {
        $ids = array_slice(EntityPickerRegistry::sanitizeIds($ids), 0, EntityPickerRegistry::MAX_SELECTED);
        $this->value = implode(',', $ids);
        $this->query = '';
        $this->emitUp(self::EVENT_CHANGE, [
            'blockId' => $this->blockId,
            'field' => $this->field,
            'value' => $this->value,
        ]);
    }

    private function isViewable(): bool
    {
        return $this->isGranted(PageBuilderPermissions::VIEW) || $this->isGranted(PageBuilderPermissions::EDIT_DRAFT);
    }

    private function denyUnlessViewable(): void
    {
        if (!$this->isViewable()) {
            throw new AccessDeniedException(sprintf('Missing permission: %s', PageBuilderPermissions::VIEW));
        }
    }

    private function isGranted(string $permission): bool
    {
        return $this->authChecker === null || $this->authChecker->isGranted($permission);
    }

    private function denyUnless(string $permission): void
    {
        if (!$this->isGranted($permission)) {
            throw new AccessDeniedException(sprintf('Missing permission: %s', $permission));
        }
    }
}
